<?php

namespace App\Actions\SalesReturn;

use App\Data\SalesReturn\CreateSalesReturnData;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\SalesReturnService;
use Illuminate\Support\Facades\DB;

class UpdateSalesReturnAction
{
    public function __construct(
        private readonly SalesReturnService $salesReturnService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function execute(SalesReturn $salesReturn, CreateSalesReturnData $data, User $actor): SalesReturn
    {
        $result = DB::transaction(function () use ($salesReturn, $data) {
            // Lock devolución + venta: editar no puede pisar un completar
            // concurrente ni revalidar contra un estado viejo.
            $locked = SalesReturn::query()->whereKey($salesReturn->id)->lockForUpdate()->firstOrFail();
            $this->salesReturnService->ensureDraft($locked);

            $transaction = Transaction::query()->whereKey($locked->transaction_id)->lockForUpdate()->firstOrFail();
            $transaction->load(['details', 'receivable']);
            $locked->load('items.product');

            $before = $this->salesReturnService->auditPayload($locked);

            $payload = $this->salesReturnService->prepareDraftPayload(
                $transaction,
                $data,
                $locked->id,
            );

            $locked->update([
                'return_type' => $payload['return_type'],
                'refund_amount' => $payload['refund_amount'],
                'credited_amount' => $payload['credited_amount'],
                'total_return_amount' => $payload['total_return_amount'],
                'notes' => $payload['notes'],
            ]);

            $locked->items()->delete();
            $locked->items()->createMany($payload['items']);

            return ['salesReturn' => $locked, 'before' => $before];
        });

        $salesReturn = $result['salesReturn'];
        $salesReturn->refresh();
        $salesReturn->load('items.product');
        $this->auditLogService->log(
            event: 'sales_return.updated',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Borrador de devolución de venta se actualizó.',
            before: $result['before'],
            after: $this->salesReturnService->auditPayload($salesReturn),
        );

        return $salesReturn;
    }
}
