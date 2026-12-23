<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\DocumentSeries;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRUD de cajas por sucursal, compartido por web y API.
 *
 * Al crear una caja se crea también su serie de venta (prefijo default
 * TRX-{code}-, editable en el mismo payload con series_prefix /
 * series_next_number o después en Configuración → Series y folios).
 * Cambiar el código no renombra el prefijo ya creado: los folios
 * históricos no se mueven.
 */
class CashRegisterService
{
    public function __construct(private readonly DocumentSeriesService $series) {}

    public function list(?int $warehouseId = null, ?int $outletId = null, bool $onlyActive = false): Collection
    {
        return CashRegister::query()
            ->with(['warehouse:id,code,name,outlet_id', 'outlet:id,code,name'])
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->when($outletId, fn ($query) => $query->where('outlet_id', $outletId))
            ->when($onlyActive, fn ($query) => $query->active())
            ->orderBy('warehouse_id')
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get();
    }

    /**
     * Cajas activas de las sucursales dadas, con su turno abierto si lo
     * hay: es lo que consume el selector al abrir turno (POS/web/API).
     */
    public function availableForWarehouses($warehouseIds): array
    {
        $ids = collect($warehouseIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return CashRegister::query()
            ->active()
            ->whereIn('warehouse_id', $ids)
            ->with(['cashierShifts' => fn ($query) => $query->open()->with('user:id,name')->latest('opened_at')])
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get()
            ->map(fn (CashRegister $register) => $this->payload($register))
            ->all();
    }

    public function create(array $data): CashRegister
    {
        $warehouse = $this->resolveWarehouse($data);

        return DB::transaction(function () use ($data, $warehouse) {
            $register = CashRegister::create([
                'warehouse_id' => $warehouse->id,
                'outlet_id' => $warehouse->outlet_id,
                'name' => $data['name'],
                'code' => strtoupper(trim($data['code'])),
                'paper_size' => (int) ($data['paper_size'] ?? 80),
                'printer_name' => $data['printer_name'] ?? null,
                'printer_mode' => $data['printer_mode'] ?? null,
                'printer_host' => $data['printer_host'] ?? null,
                'printer_port' => $data['printer_port'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'sort_order' => (int) ($data['sort_order']
                    ?? (CashRegister::where('warehouse_id', $warehouse->id)->max('sort_order') + 1)),
            ]);

            $this->syncSeries($register, $data);

            return $register->fresh(['warehouse:id,code,name,outlet_id', 'outlet:id,code,name']);
        });
    }

    public function update(CashRegister $register, array $data): CashRegister
    {
        return DB::transaction(function () use ($register, $data) {
            $register = CashRegister::query()->whereKey($register->id)->lockForUpdate()->firstOrFail();

            if (isset($data['warehouse_id']) || isset($data['outlet_id'])) {
                $warehouse = $this->resolveWarehouse($data, $register);
                if ((int) $warehouse->id !== (int) $register->warehouse_id
                    && ($register->cashierShifts()->exists() || $register->transactions()->exists())) {
                    throw ValidationException::withMessages([
                        'warehouse_id' => 'La caja ya tiene turnos o ventas; no se puede mover de sucursal. Desactívala y crea otra en la nueva sucursal.',
                    ]);
                }
                $register->warehouse_id = $warehouse->id;
                $register->outlet_id = $warehouse->outlet_id;
            }

            if (array_key_exists('is_active', $data)
                && ! $data['is_active']
                && $register->cashierShifts()->open()->exists()) {
                throw ValidationException::withMessages([
                    'is_active' => 'La caja tiene un turno abierto; ciérralo antes de desactivarla.',
                ]);
            }

            foreach (['name', 'paper_size', 'printer_name', 'printer_mode', 'printer_host', 'printer_port', 'is_active', 'sort_order'] as $field) {
                if (array_key_exists($field, $data)) {
                    $register->{$field} = $data[$field];
                }
            }
            if (isset($data['code'])) {
                $register->code = strtoupper(trim($data['code']));
            }
            $register->save();

            $this->syncSeries($register, $data);

            return $register->fresh(['warehouse:id,code,name,outlet_id', 'outlet:id,code,name']);
        });
    }

    public function delete(CashRegister $register): void
    {
        if ($register->cashierShifts()->exists() || $register->transactions()->exists()) {
            throw ValidationException::withMessages([
                'cash_register' => 'La caja ya tiene turnos o ventas y no se puede eliminar; desactívala.',
            ]);
        }

        // Su serie de venta se borra en cascada con la caja.
        $register->delete();
    }

    public function payload(CashRegister $register): array
    {
        // availableForWarehouses() precarga solo el turno abierto.
        $openShift = $register->relationLoaded('cashierShifts')
            ? $register->cashierShifts->first()
            : $register->openShift();

        $series = DocumentSeries::query()
            ->where('warehouse_id', $register->warehouse_id)
            ->where('document_type', 'venta')
            ->where('cash_register_id', $register->id)
            ->first();

        return [
            'id' => $register->id,
            'warehouse_id' => (int) $register->warehouse_id,
            'warehouse_name' => $register->warehouse?->name,
            'warehouse_code' => $register->warehouse?->code,
            'outlet_id' => $register->outlet_id ? (int) $register->outlet_id : null,
            'outlet_name' => $register->outlet?->name,
            'name' => $register->name,
            'code' => $register->code,
            'paper_size' => (int) $register->paper_size,
            'printer_name' => $register->printer_name,
            'printer_mode' => $register->printer_mode,
            'printer_host' => $register->printer_host,
            'printer_port' => $register->printer_port ? (int) $register->printer_port : null,
            'is_active' => (bool) $register->is_active,
            'sort_order' => (int) $register->sort_order,
            'open_shift' => $openShift ? [
                'id' => $openShift->id,
                'user_id' => $openShift->user_id,
                'user_name' => $openShift->user?->name,
                'opened_at' => optional($openShift->opened_at)?->toISOString(),
            ] : null,
            'series' => [
                'prefix' => $series?->prefix ?? $register->defaultSeriesPrefix(),
                'next_number' => $series ? $this->series->payload($series)['next_number'] : 1,
                'last_number' => $series?->last_number !== null ? (int) $series->last_number : null,
                'next_folio' => $series ? $this->series->payload($series)['next_folio'] : $register->defaultSeriesPrefix().str_pad('1', DocumentSeriesService::PADDING, '0', STR_PAD_LEFT),
            ],
        ];
    }

    private function syncSeries(CashRegister $register, array $data): void
    {
        $hasPrefix = array_key_exists('series_prefix', $data) && $data['series_prefix'] !== null;
        $hasNext = array_key_exists('series_next_number', $data) && $data['series_next_number'] !== null;

        if (! $hasPrefix && ! $hasNext) {
            // Serie propia desde el alta, con su prefijo por defecto.
            $this->series->ensureSeries('venta', (int) $register->warehouse_id, $register->id);

            return;
        }

        $current = $this->series->ensureSeries('venta', (int) $register->warehouse_id, $register->id);
        $this->series->configure(
            'venta',
            (int) $register->warehouse_id,
            $hasPrefix ? (string) $data['series_prefix'] : $current->prefix,
            $hasNext ? (int) $data['series_next_number'] : (int) $current->next_number,
            $register->id,
        );
    }

    private function resolveWarehouse(array $data, ?CashRegister $register = null): Warehouse
    {
        $warehouse = null;
        if (! empty($data['warehouse_id'])) {
            $warehouse = Warehouse::with('outlet')->find($data['warehouse_id']);
        } elseif (! empty($data['outlet_id'])) {
            $warehouse = Warehouse::with('outlet')
                ->where('outlet_id', $data['outlet_id'])
                ->whereIn('type', ['main', 'branch'])
                ->active()
                ->orderBy('sort_order')->orderBy('code')
                ->first();
        } elseif ($register) {
            $warehouse = Warehouse::with('outlet')->find($register->warehouse_id);
        }

        if (! $warehouse) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Selecciona la sucursal de la caja.',
            ]);
        }
        if (! $warehouse->is_active) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'La sucursal seleccionada está inactiva.',
            ]);
        }
        if (! empty($data['outlet_id']) && $warehouse->outlet_id
            && (int) $data['outlet_id'] !== (int) $warehouse->outlet_id) {
            throw ValidationException::withMessages([
                'outlet_id' => 'La sucursal (outlet) no coincide con el almacén de venta.',
            ]);
        }
        if ($warehouse->type === 'warehouse') {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Ese es un almacén, no una sucursal de venta; no puede tener cajas.',
            ]);
        }
        if ($warehouse->outlet && ! $warehouse->outlet->is_sales_enabled) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Esa sucursal no está habilitada para ventas; no puede tener cajas.',
            ]);
        }

        return $warehouse;
    }
}
