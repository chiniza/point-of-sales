<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponder;
use App\Models\Warehouse;
use App\Services\DocumentSeriesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Series/folios por sucursal por API: listar (todas o de una sucursal)
 * y configurar prefijo + siguiente número. La asignación de folios no
 * se expone suelta: ocurre dentro de la transacción de cada documento.
 */
class DocumentSeriesController extends Controller
{ use \App\Http\Controllers\Concerns\ScopesWarehouses;
    use ApiResponder;

    public function __construct(private readonly DocumentSeriesService $series) {}

    public function index(Request $request): JsonResponse
    {
        $warehouses = Warehouse::active()->whereIn('id',$this->scopedWarehouseIds($request))
            ->when($request->integer('warehouse_id'), fn ($q, $id) => $q->where('id', $id))
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'code', 'name']);

        return $this->ok([
            'types' => $this->series->types(),
            'series' => $this->series->listForWarehouses($warehouses),
        ]);
    }

    public function update(Request $request, Warehouse $warehouse, string $type): JsonResponse
    { $this->assertWarehouseScope($request,$warehouse->id);
        $data = $request->validate([
            'prefix' => ['present', 'nullable', 'string', 'max:30'],
            'next_number' => ['required', 'integer', 'min:1'],
            // Serie de venta de una caja de esta sucursal (opcional).
            'cash_register_id' => ['nullable', 'integer', 'exists:cash_registers,id'],
        ]);

        $series = $this->series->configure(
            $type,
            $warehouse->id,
            (string) ($data['prefix'] ?? ''),
            (int) $data['next_number'],
            ! empty($data['cash_register_id']) ? (int) $data['cash_register_id'] : null,
        );

        return $this->ok($this->series->payload($series), 'Serie actualizada.');
    }
}
