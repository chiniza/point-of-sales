<?php

namespace App\Http\Controllers\Apps;

use App\Exports\CustomersExport;
use App\Exports\JournalExport;
use App\Exports\ProductsExport;
use App\Exports\TransactionsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportExport\ImportFileRequest;
use App\Imports\CustomersImport;
use App\Imports\ProductsImport;
use App\Models\Outlet;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Facades\Excel;

class ImportExportController extends Controller
{
    public function __construct(private readonly OutletAccessService $outletAccessService) {}

    public function exportProducts()
    {
        return Excel::download(new ProductsExport, 'productos.xlsx');
    }

    public function exportCustomers()
    {
        return Excel::download(new CustomersExport, 'clientes.xlsx');
    }

    public function exportTransactions(Request $request)
    {
        $warehouseIds = $request->user()->isSuperAdmin()
            ? null
            : $this->outletAccessService->warehousesFor($request->user())->pluck('id')->all();
        $includeLegacy = Outlet::active()->count() <= 1;

        return Excel::download(new TransactionsExport($request, $warehouseIds, $includeLegacy), 'transacciones.xlsx');
    }

    public function exportJournal(Request $request)
    {
        $warehouseIds = $request->user()->isSuperAdmin()
            ? null
            : $this->outletAccessService->warehousesFor($request->user())->pluck('id')->all();
        $includeLegacy = Outlet::active()->count() <= 1;

        return Excel::download(new JournalExport($request, $warehouseIds, $includeLegacy), 'diario.xlsx');
    }

    public function importProducts(ImportFileRequest $request)
    {
        $dryRun = $request->boolean('dry_run');
        $import = new ProductsImport($dryRun);
        Excel::import($import, $request->file('file'));

        $successCount = $import->getRowCount();
        $errors = $import->getErrors();
        if ($dryRun) {
            $counts = collect($import->getPreview())->countBy('action');
            $message = "Simulación sin guardar: {$counts->get('create',0)} nuevos, {$counts->get('update',0)} cambios, {$counts->get('no_change',0)} sin cambio.";
        } else {
            $message = "Importación terminada. {$successCount} productos importados.";
        }
        if ($errors !== []) {
            $message .= ' '.count($errors).' filas con error: '.implode(' | ', array_slice($errors, 0, 5));
        }

        return back()->with($errors === [] ? 'success' : 'warning', $message);
    }

    public function importCustomers(ImportFileRequest $request)
    {
        $import = new CustomersImport;
        Excel::import($import, $request->file('file'));

        return back()->with('success', 'Importación de clientes completada.');
    }

    public function downloadTemplate(string $type)
    {
        $headings = match ($type) {
            'products' => ['codigo_barras', 'sku', 'nombre', 'descripcion', 'categoria', 'precio_compra', 'precio_venta', 'existencia', 'existencia_minima', 'existencia_maxima', 'tipo_iva', 'tasa_iva', 'clave_sat_producto_servicio', 'clave_sat_unidad', 'objeto_impuesto_sat'],
            'customers' => ['nombre', 'telefono', 'direccion'],
            default => abort(404),
        };

        return Excel::download(
            new class($headings) implements FromArray, WithHeadings
            {
                public function __construct(private array $headings) {}

                public function headings(): array
                {
                    return $this->headings;
                }

                public function array(): array
                {
                    return [];
                }
            },
            "plantilla-".($type === 'products' ? 'productos' : 'clientes').'.xlsx'
        );
    }
}
