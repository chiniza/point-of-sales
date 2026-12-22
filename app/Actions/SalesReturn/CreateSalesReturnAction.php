<?php

namespace App\Actions\SalesReturn;

use App\Data\SalesReturn\CreateSalesReturnData;
use App\Models\SalesReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\SalesReturnService;
use Illuminate\Support\Facades\DB;

class CreateSalesReturnAction
{
    public function __construct(
        private readonly SalesReturnService $salesReturnService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function execute(Transaction $transaction, CreateSalesReturnData $data, User $actor): SalesReturn
    {
        $salesReturn = DB::transaction(function () use ($transaction, $data, $actor) {
            // Lock de la venta y cálculo dentro de la transacción: el tope
            // vendido-devuelto se valida contra el estado ya serializado.
            $lockedTransaction = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            $lockedTransaction->load(['details', 'receivable']);

            $payload = $this->salesReturnService->prepareDraftPayload($lockedTransaction, $data);

            $salesReturn = SalesReturn::create([
                'code' => $this->salesReturnService->generateCode($lockedTransaction->warehouse_id),
                'transaction_id' => $lockedTransaction->id,
                'customer_id' => $lockedTransaction->customer_id,
                'cashier_id' => $actor->id,
                'status' => 'draft',
                'return_type' => $payload['return_type'],
                'refund_amount' => $payload['refund_amount'],
                'credited_amount' => $payload['credited_amount'],
                'total_return_amount' => $payload['total_return_amount'],
                'notes' => $payload['notes'],
            ]);

            $salesReturn->items()->createMany($payload['items']);

            return $salesReturn;
        });

        $salesReturn->load('items.product');
        $this->auditLogService->log(
            event: 'sales_return.created',
            module: 'sales_returns',
            auditable: $salesReturn,
            description: 'Borrador de devolución de venta se creó.',
            after: $this->salesReturnService->auditPayload($salesReturn),
        );

        return $salesReturn;
    }
}
