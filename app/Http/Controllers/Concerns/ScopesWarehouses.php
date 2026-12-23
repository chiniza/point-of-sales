<?php
namespace App\Http\Controllers\Concerns;
use App\Models\Warehouse;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
trait ScopesWarehouses { protected function scopedWarehouseIds(Request $r){ return app(OutletAccessService::class)->warehousesFor($r->user())->pluck('id'); } protected function assertWarehouseScope(Request $r,$warehouseId): void { abort_unless($warehouseId && $this->scopedWarehouseIds($r)->contains((int)$warehouseId),404,'No se encontró la sucursal en tu alcance.'); } }
