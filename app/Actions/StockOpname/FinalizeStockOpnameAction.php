<?php

namespace App\Actions\StockOpname;

use App\Models\StockOpname;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\StockOpnameService;
use Illuminate\Support\Facades\DB;use Illuminate\Validation\ValidationException;use App\Services\ErpOperationsService;

class FinalizeStockOpnameAction
{
    public function __construct(
        private readonly StockOpnameService $stockOpnameService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function execute(StockOpname $stockOpname, User $actor): StockOpname
    {
        $this->stockOpnameService->ensureDraft($stockOpname);

        $stockOpname->load('items.product');
        $beforeStatus = $stockOpname->status;

        $this->stockOpnameService->ensureAdjustmentReasons($stockOpname);
        if($stockOpname->blind_count){$counter=(int)($stockOpname->assigned_to??$stockOpname->created_by);if($counter&&$counter===$actor->id)throw ValidationException::withMessages(['approved_by'=>'Quien cuenta no aprueba su conteo.']);app(ErpOperationsService::class)->validateBlindCount($stockOpname,$counter,$actor->id);$stockOpname->approved_by=$actor->id;}

        DB::transaction(function () use ($stockOpname, $actor) {
            foreach ($stockOpname->items as $item) {
                $this->stockOpnameService->applyItemAdjustment($stockOpname, $item, $actor->id);
            }

            $stockOpname->update([
                'status' => 'finalized',
                'finalized_by' => $actor->id,
                'finalized_at'=>now(),'approved_by'=>$stockOpname->approved_by,
            ]);
        });

        $stockOpname->refresh();
        $stockOpname->load('items.product');

        $this->auditLogService->log(
            event: 'stock.opname.finalized',
            module: 'stock',
            auditable: $stockOpname,
            description: 'Inventario físico se finalizó.',
            before: ['status' => $beforeStatus?->value],
            after: ['status' => $stockOpname->status?->value],
            meta: $this->stockOpnameService->auditMeta($stockOpname),
        );

        return $stockOpname;
    }
}
