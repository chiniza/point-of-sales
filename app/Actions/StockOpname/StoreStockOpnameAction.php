<?php

namespace App\Actions\StockOpname;

use App\Data\StockOpname\StockOpnameData;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\StockOpnameService;
use Illuminate\Support\Facades\DB;

class StoreStockOpnameAction
{
    public function __construct(
        private readonly StockOpnameService $stockOpnameService,
    ) {}

    public function execute(StockOpnameData $data, ?User $actor): StockOpname
    {
        // Folio de serie + documento en la misma transacción: si el
        // conteo no se crea, el folio no se quema.
        return DB::transaction(function()use($data,$actor){$o=StockOpname::create([
            'code' => $this->stockOpnameService->generateCode($data->warehouseId),
            'warehouse_id' => $data->warehouseId,
            'notes' => $data->notes,
            'status' => 'draft',
            'created_by' => $actor?->id,
        ]);$this->stockOpnameService->addRotatingTraps($o);return $o;});
    }
}
