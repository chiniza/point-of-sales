<?php

namespace App\Exports;

use App\Models\Product;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ProductsExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping
{
    public function collection()
    {
        return Product::with(['category', 'supplier', 'brand'])->orderBy('title')->get();
    }

    public function headings(): array
    {
        return ['Código de barras', 'SKU', 'Nombre', 'Categoría', 'Proveedor', 'Marca', 'Precio de compra', 'Precio de venta', 'Existencia', 'Existencia mínima', 'Existencia máxima', 'Tipo de IVA', 'Tasa de IVA', 'Clave SAT producto/servicio', 'Clave SAT unidad', 'Objeto de impuesto SAT'];
    }

    public function map($product): array
    {
        return [
            $product->barcode,
            $product->sku,
            $product->title,
            $product->category?->name ?? '',
            $product->supplier?->name ?? '',
            $product->brand?->name ?? '',
            (int) $product->buy_price,
            (int) $product->sell_price,
            (int) $product->stock,
            (int) ($product->min_stock ?? 0),
            (int) ($product->max_stock ?? 0),
            $product->tax_type ?? 'inclusive',
            (float) ($product->tax_rate ?? 16.00),
            $product->sat_clave_prod_serv ?? '01010101',
            $product->sat_clave_unidad ?? 'H87',
            $product->sat_objeto_imp ?? '02',
        ];
    }
}
