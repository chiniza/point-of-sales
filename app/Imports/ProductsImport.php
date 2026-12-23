<?php

namespace App\Imports;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\ImageUploadService;
use App\Services\SafeUrlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;

// OJO: sin WithBatchInserts. model() usa updateOrCreate, que ya guarda la
// fila; con batch inserts Maatwebsite volvía a insertar el mismo modelo y
// tronaba el único de barcode/sku (23000) tumbando todo el lote.
class ProductsImport implements ToModel, WithChunkReading, WithHeadingRow, WithValidation
{
    private int $rowCount = 0;

    /** @var string[] */
    private array $errors = [];
    /** @var array<int,array<string,mixed>> */
    private array $preview = [];
    public function __construct(private readonly bool $dryRun = false) {}

    /** Encabezados en español (plantilla actual) y legacy en indonesio. */
    private function val(array $row, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    public function model(array $row)
    {
        if ($this->dryRun) { $this->previewRow($row); return null; }
        $this->rowCount++;
        $categoryName = trim((string) ($this->val($row, 'categoria', 'kategori') ?? 'General'));
        $category = Category::firstOrCreate(
            ['name' => $categoryName],
            ['description' => '', 'image' => 'default.png']
        );

        $barcode = (string) ($this->val($row, 'codigo_barras', 'barcode') ?? '');
        $claveSat = preg_replace('/\D/', '', (string) ($this->val($row, 'clave_sat_producto_servicio', 'sat_clave_prod_serv') ?? ''));
        $claveUnidad = strtoupper(trim((string) ($this->val($row, 'clave_sat_unidad', 'sat_clave_unidad') ?? '')));
        $objetoImp = trim((string) ($this->val($row, 'objeto_impuesto_sat', 'sat_objeto_imp') ?? ''));

        $supplierName = trim((string) ($this->val($row, 'proveedor', 'supplier') ?? ''));
        $supplier = $supplierName !== '' ? Supplier::firstOrCreate(['name' => $supplierName]) : null;

        $brandName = trim((string) ($this->val($row, 'marca', 'brand') ?? ''));
        $brand = $brandName !== '' ? Brand::firstOrCreate(['name' => $brandName]) : null;

        // Imagen por URL (columna imagen/image/imagen_url): descarga,
        // convierte a WebP y asigna. Si falla, el producto importa igual
        // y el error queda reportado por fila.
        $imageName = $this->downloadImage(trim((string) ($this->val($row, 'imagen', 'image', 'imagen_url', 'image_url') ?? '')), $barcode);

        try {
            DB::transaction(function () use ($row, $barcode, $category, $supplier, $brand, $imageName, $claveSat, $claveUnidad, $objetoImp) {
                $product = Product::updateOrCreate(
                    ['barcode' => $barcode],
                    [
                        'sku' => $this->val($row, 'sku') ?? $barcode,
                        'title' => $this->val($row, 'nombre', 'nama') ?? '',
                        'description' => $this->val($row, 'descripcion', 'deskripsi') ?? '',
                        'category_id' => $category->id,
                        'supplier_id' => $supplier?->id,
                        ...($brand ? ['brand_id' => $brand->id] : []),
                        ...($imageName ? ['image' => $imageName] : []),
                        'buy_price' => (int) ($this->val($row, 'precio_compra', 'harga_beli') ?? 0),
                        'sell_price' => (int) ($this->val($row, 'precio_venta', 'harga_jual') ?? 0),
                        'stock' => (int) ($this->val($row, 'existencia', 'stok') ?? 0),
                        'min_stock' => (int) ($this->val($row, 'existencia_minima', 'min_stok') ?? 0),
                        'max_stock' => (int) ($this->val($row, 'existencia_maxima', 'max_stok') ?? 0),
                        'tax_type' => $this->val($row, 'tipo_iva', 'tipe_pajak') ?? 'inclusive',
                        'tax_rate' => (float) ($this->val($row, 'tasa_iva', 'tarif_pajak') ?? 16.00),
                        // Sin clave en el archivo queda la genérica; el aviso de
                        // facturación impide timbrar así con PAC real.
                        'sat_clave_prod_serv' => $claveSat !== '' && strlen($claveSat) <= 8 ? str_pad($claveSat, 8, '0', STR_PAD_LEFT) : '01010101',
                        'sat_clave_unidad' => preg_match('/^[A-Z0-9]{2,3}$/', $claveUnidad) ? $claveUnidad : 'H87',
                        'sat_objeto_imp' => in_array($objetoImp, ['01', '02', '03', '04'], true) ? $objetoImp : '02',
                    ]
                );

                // Stock operativo: la existencia del archivo va al almacén
                // principal (product_warehouse); products.stock es solo el
                // agregado = suma de todos los almacenes. Sin esto el POS,
                // que lee el pivot, veía 0 aunque el CSV trajera existencia.
                $warehouse = Warehouse::active()->where('type', 'main')
                    ->orderBy('sort_order')->orderBy('code')->first()
                    ?? Warehouse::active()->orderBy('sort_order')->orderBy('code')->first();
                if ($warehouse) {
                    ProductWarehouse::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouse->id)->lockForUpdate()->first();
                    ProductWarehouse::updateOrCreate(
                        ['product_id' => $product->id, 'warehouse_id' => $warehouse->id],
                        ['stock' => (int) ($this->val($row, 'existencia', 'stok') ?? 0)]
                    );
                    $product->update(['stock' => (int) ProductWarehouse::where('product_id', $product->id)->sum('stock')]);
                }
            });
        } catch (\Throwable $e) {
            // Una fila mala no tumba el lote: se registra y se sigue.
            $this->rowCount--;
            $this->errors[] = ($barcode !== '' ? $barcode.': ' : '').$e->getMessage();
        }

        return null;
    }

    private function previewRow(array $row): void
    {
        $barcode=(string)($this->val($row,'codigo_barras','barcode')??'');
        $sku=(string)($this->val($row,'sku')??$barcode);
        $existing=Product::where('barcode',$barcode)->first();
        $skuOwner=Product::where('sku',$sku)->where('barcode','!=',$barcode)->first();
        $incoming=['title'=>$this->val($row,'nombre','nama')??'','buy_price'=>(int)($this->val($row,'precio_compra','harga_beli')??0),'sell_price'=>(int)($this->val($row,'precio_venta','harga_jual')??0),'stock'=>(int)($this->val($row,'existencia','stok')??0),'tax_rate'=>(float)($this->val($row,'tasa_iva','tarif_pajak')??16)];
        if($barcode===''||$incoming['title']===''){ $this->errors[]='Fila sin código/nombre.'; $this->preview[]=['barcode'=>$barcode,'action'=>'error']; return; }
        if($skuOwner){ $this->errors[]=$barcode.': SKU duplicado con otro código.'; $this->preview[]=['barcode'=>$barcode,'action'=>'error','reason'=>'sku_duplicado']; return; }
        if(!$existing){ $this->preview[]=['barcode'=>$barcode,'action'=>'create','changes'=>$incoming]; $this->rowCount++; return; }
        $changes=[]; foreach($incoming as $k=>$v) if((string)$existing->{$k}!==(string)$v) $changes[$k]=['from'=>$existing->{$k},'to'=>$v];
        $this->preview[]=['barcode'=>$barcode,'action'=>$changes?'update':'no_change','changes'=>$changes]; $this->rowCount++;
    }
    public function getPreview(): array { return $this->preview; }
    public function isDryRun(): bool { return $this->dryRun; }
    private function downloadImage(string $url, string $barcode): ?string
    {
        if ($url === '') {
            return null;
        }
        if (! app(SafeUrlService::class)->isPublicHttpUrl($url)) {
            $this->errors[] = $barcode.': URL de imagen no válida.';

            return null;
        }
        try {
            $response = Http::timeout(20)->withoutRedirecting()->withHeaders(['User-Agent' => 'TMHC-POS-Import/1.0'])->get($url);
            if (! $response->successful() || strlen($response->body()) > 10 * 1024 * 1024) {
                $this->errors[] = $barcode.': no se pudo descargar la imagen ('.$response->status().').';

                return null;
            }
            $path = app(ImageUploadService::class)->storeContents($response->body(), 'products');
            if (! $path) {
                $this->errors[] = $barcode.': la URL no devolvió una imagen válida.';

                return null;
            }

            return basename($path);
        } catch (\Throwable $e) {
            $this->errors[] = $barcode.': error descargando imagen: '.$e->getMessage();

            return null;
        }
    }

    public function rules(): array
    {
        return [
            'codigo_barras' => ['required_without:barcode'],
            'barcode' => ['required_without:codigo_barras'],
            'nombre' => ['required_without:nama', 'nullable', 'string', 'max:255'],
            'nama' => ['required_without:nombre', 'nullable', 'string', 'max:255'],
            'precio_compra' => ['nullable', 'numeric', 'min:0'],
            'precio_venta' => ['nullable', 'numeric', 'min:0'],
            'clave_sat_producto_servicio' => ['nullable', 'regex:/^\d{1,8}$/'],
            'clave_sat_unidad' => ['nullable', 'regex:/^[A-Za-z0-9]{2,3}$/'],
            'objeto_impuesto_sat' => ['nullable', 'in:01,02,03,04'],
            'imagen' => ['nullable', 'url', 'max:2048'],
        ];
    }

    public function customValidationMessages()
    {
        return [
            'codigo_barras.required_without' => 'El código de barras es obligatorio.',
            'nombre.required_without' => 'El nombre del producto es obligatorio.',
            'clave_sat_producto_servicio.regex' => 'La clave SAT de producto/servicio debe tener 8 dígitos.',
        ];
    }

    public function chunkSize(): int
    {
        return 100;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    /** @return string[] */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
