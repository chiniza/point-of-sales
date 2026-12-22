<?php

namespace App\Services;

use App\Models\DocumentFolioAllocation;
use App\Models\DocumentSeries;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Series/folios por sucursal (warehouse = sucursal operativa: así cuelgan
 * venta, renta, cotización e inventario de su sucursal).
 *
 * Asignación atómica: lockForUpdate sobre la fila de la serie dentro de
 * la transacción del documento (si el caller ya abrió una, se suma a
 * ella y un rollback no quema el folio). La bitácora
 * document_folio_allocations tiene únicos por
 * sucursal+tipo+prefijo+número y por folio completo: aunque dos
 * sucursales compartan prefijo, nunca sale el mismo folio dos veces
 * (la segunda salta al siguiente número libre; para secuencias limpias
 * por sucursal se recomienda prefijo distinto, ej. REN-VH- / REN-CT-).
 * También se salta cualquier folio que ya exista en la tabla del
 * documento (folios históricos previos a las series).
 *
 * Sin sucursal (warehouse_id null) allocate() devuelve null y el caller
 * conserva su folio legado: no se inventa una serie global.
 */
class DocumentSeriesService
{
    /** tipo => [etiqueta, prefijo por defecto, tabla documento, columna folio] */
    public const TYPES = [
        'venta' => ['Ticket de venta', 'TRX-', 'transactions', 'invoice'],
        'renta' => ['Renta', 'REN-', 'rentals', 'folio'],
        'cotizacion' => ['Cotización', 'COT-', 'quotations', 'folio'],
        'devolucion' => ['Devolución de venta', 'DEV-', 'sales_returns', 'code'],
        'entrada' => ['Entrada de inventario (recepción)', 'ENT-', 'goods_receivings', 'document_number'],
        'salida' => ['Salida de inventario (devolución a proveedor)', 'SAL-', 'supplier_returns', 'document_number'],
        'traspaso' => ['Traspaso entre sucursales', 'TRA-', 'stock_transfers', 'document_number'],
        'opname' => ['Conteo físico (opname)', 'OPN-', 'stock_opnames', 'code'],
        'orden_compra' => ['Orden de compra', 'OC-', 'purchase_orders', 'document_number'],
    ];

    public const PADDING = 6;

    public function types(): array
    {
        return collect(self::TYPES)
            ->map(fn ($t, $key) => ['type' => $key, 'label' => $t[0], 'default_prefix' => $t[1]])
            ->values()->all();
    }

    public function assertType(string $type): void
    {
        if (! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages([
                'document_type' => 'Tipo de documento no válido: '.$type,
            ]);
        }
    }

    /**
     * Folio siguiente de la serie, o null si no hay sucursal.
     * Seguro dentro de la transacción del documento (recomendado) o suelto.
     */
    public function allocate(string $type, ?int $warehouseId): ?string
    {
        $this->assertType($type);
        if (! $warehouseId) {
            return null;
        }

        if (DB::transactionLevel() > 0) {
            return $this->allocateOnce($type, $warehouseId);
        }

        // Suelto: transacción propia con reintento ante colisión única /
        // bloqueo (SQLite) o deadlock (MySQL); el lock de la serie hace
        // que en la práctica no colisione.
        return retry(10, fn () => DB::transaction(
            fn () => $this->allocateOnce($type, $warehouseId)
        ), 100, fn ($e) => $e instanceof QueryException);
    }

    private function allocateOnce(string $type, int $warehouseId): string
    {
        $series = $this->ensureSeries($type, $warehouseId);
        $series = DocumentSeries::whereKey($series->id)->lockForUpdate()->firstOrFail();

        [, , $table, $column] = self::TYPES[$type];
        $number = max(1, (int) $series->next_number);

        while (true) {
            $folio = $series->format($number);
            $taken = DocumentFolioAllocation::where('folio', $folio)->exists()
                || (Schema::hasTable($table)
                    && DB::table($table)->where($column, $folio)->exists());
            if (! $taken) {
                break;
            }
            $number++;
        }

        DocumentFolioAllocation::create([
            'document_series_id' => $series->id,
            'warehouse_id' => $warehouseId,
            'document_type' => $type,
            'prefix' => $series->prefix,
            'number' => $number,
            'folio' => $folio,
        ]);
        $series->update(['next_number' => $number + 1, 'last_number' => $number]);

        return $folio;
    }

    public function ensureSeries(string $type, int $warehouseId): DocumentSeries
    {
        $this->assertType($type);

        // insertOrIgnore: dos procesos creando la serie a la vez no
        // revientan por el único sucursal+tipo.
        DB::table('document_series')->insertOrIgnore([
            'warehouse_id' => $warehouseId,
            'document_type' => $type,
            'prefix' => self::TYPES[$type][1],
            'next_number' => 1,
            'last_number' => null,
            'padding' => self::PADDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DocumentSeries::where('warehouse_id', $warehouseId)
            ->where('document_type', $type)->firstOrFail();
    }

    /**
     * Configura prefijo y siguiente número. El siguiente debe ser mayor
     * que el último usado con ese prefijo en la sucursal (o, si el
     * prefijo es nuevo, no colisionar con un folio ya asignado/existente).
     */
    public function configure(string $type, int $warehouseId, string $prefix, int $nextNumber): DocumentSeries
    {
        $this->assertType($type);
        $prefix = strtoupper(trim($prefix));

        if ($prefix !== '' && ! preg_match('/^[A-Z0-9][A-Z0-9\-_\/]*$/', $prefix)) {
            throw ValidationException::withMessages([
                'prefix' => 'El prefijo solo admite letras, números, guion, guion bajo y diagonal.',
            ]);
        }
        if (preg_match('/\d$/', $prefix)) {
            throw ValidationException::withMessages([
                'prefix' => 'El prefijo no puede terminar en número (se confundiría con el folio). Termínalo en guion, ej. REN-VH-.',
            ]);
        }
        if ($nextNumber < 1) {
            throw ValidationException::withMessages([
                'next_number' => 'El siguiente número debe ser mayor a cero.',
            ]);
        }

        return DB::transaction(function () use ($type, $warehouseId, $prefix, $nextNumber) {
            $series = $this->ensureSeries($type, $warehouseId);
            $series = DocumentSeries::whereKey($series->id)->lockForUpdate()->firstOrFail();

            $lastUsed = DocumentFolioAllocation::where('warehouse_id', $warehouseId)
                ->where('document_type', $type)
                ->where('prefix', $prefix)
                ->max('number');
            // Mismo prefijo: tampoco bajar del último asignado aunque la
            // bitácora se hubiera purgado.
            if ($prefix === $series->prefix && $series->last_number !== null) {
                $lastUsed = max((int) $lastUsed, (int) $series->last_number);
            }
            if ($lastUsed !== null && $nextNumber <= (int) $lastUsed) {
                throw ValidationException::withMessages([
                    'next_number' => "El siguiente número debe ser mayor que el último usado ({$lastUsed}) con el prefijo {$prefix} en esta sucursal.",
                ]);
            }

            $candidate = $prefix.str_pad((string) $nextNumber, self::PADDING, '0', STR_PAD_LEFT);
            [, , $table, $column] = self::TYPES[$type];
            if (DocumentFolioAllocation::where('folio', $candidate)->exists()
                || (Schema::hasTable($table) && DB::table($table)->where($column, $candidate)->exists())) {
                throw ValidationException::withMessages([
                    'next_number' => "El folio {$candidate} ya existe; elige un número mayor o cambia el prefijo.",
                ]);
            }

            $series->update([
                'prefix' => $prefix,
                'next_number' => $nextNumber,
                'last_number' => $lastUsed !== null ? (int) $lastUsed : null,
            ]);

            return $series->fresh();
        });
    }

    /**
     * Todas las series de las sucursales dadas (persistidas o con
     * valores por defecto, sin crear filas al solo consultar).
     */
    public function listForWarehouses($warehouses): array
    {
        $existing = DocumentSeries::whereIn('warehouse_id', collect($warehouses)->pluck('id'))
            ->get()->keyBy(fn ($s) => $s->warehouse_id.':'.$s->document_type);

        $rows = [];
        foreach ($warehouses as $warehouse) {
            foreach (self::TYPES as $type => [$label, $defaultPrefix]) {
                $series = $existing->get($warehouse->id.':'.$type);
                $rows[] = [
                    'id' => $series?->id,
                    'warehouse_id' => (int) $warehouse->id,
                    'warehouse_name' => $warehouse->name,
                    'warehouse_code' => $warehouse->code,
                    'document_type' => $type,
                    'label' => $label,
                    'prefix' => $series?->prefix ?? $defaultPrefix,
                    'next_number' => (int) ($series?->next_number ?? 1),
                    'last_number' => $series?->last_number !== null ? (int) $series->last_number : null,
                    'next_folio' => ($series?->prefix ?? $defaultPrefix)
                        .str_pad((string) ($series?->next_number ?? 1), self::PADDING, '0', STR_PAD_LEFT),
                ];
            }
        }

        return $rows;
    }

    public function payload(DocumentSeries $series): array
    {
        $warehouse = $series->warehouse ?? Warehouse::find($series->warehouse_id);

        return [
            'id' => $series->id,
            'warehouse_id' => (int) $series->warehouse_id,
            'warehouse_name' => $warehouse?->name,
            'warehouse_code' => $warehouse?->code,
            'document_type' => $series->document_type,
            'label' => self::TYPES[$series->document_type][0],
            'prefix' => $series->prefix,
            'next_number' => (int) $series->next_number,
            'last_number' => $series->last_number !== null ? (int) $series->last_number : null,
            'next_folio' => $series->next_folio,
        ];
    }
}
