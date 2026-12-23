<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Warehouse;
use App\Services\DocumentSeriesService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Configuración de series/folios por sucursal (prefijo + siguiente número). */
class DocumentSeriesController extends Controller
{ use \App\Http\Controllers\Concerns\ScopesWarehouses;
    public function __construct(private readonly DocumentSeriesService $series) {}

    public function index(Request $request)
    {
        $warehouses = Warehouse::active()->whereIn('id',$this->scopedWarehouseIds($request))->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'code', 'name']);

        return Inertia::render(Appearance::page($request->user(), 'Dashboard/Settings/DocumentSeries'), [
            'warehouses' => $warehouses,
            'types' => $this->series->types(),
            'series' => $this->series->listForWarehouses($warehouses),
        ]);
    }

    public function update(Request $request, Warehouse $warehouse, string $type)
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

        return back()->with('success', "Serie {$series->document_type} de {$warehouse->name}: siguiente folio {$series->next_folio}.");
    }
}
