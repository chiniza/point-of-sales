<?php

namespace App\Actions\Receivables;

use App\Data\Receivables\PayReceivableData;
use App\Enums\PaymentApprovalStatus;
use App\Enums\PaymentStatus;
use App\Models\BankAccount;
use App\Models\Outlet;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\MoneyLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records payments against a customer receivable and syncs the linked transaction status.
 *
 * When the configured threshold is active and a payment exceeds it, the payment is stored as
 * pending and only touches the receivable balance once a manager approves it.
 */
class PayReceivableAction
{
    public function __construct(
        private readonly AuditLogService $auditLogService, private readonly MoneyLedgerService $ledger,
    ) {}

    public function record(Receivable $receivable, PayReceivableData $data, User $actor, ?Outlet $activeOutlet): ReceivablePayment
    {
        return DB::transaction(function () use ($receivable, $data, $actor, $activeOutlet): ReceivablePayment {
            // Lock the receivable row so concurrent payments cannot double-apply past the remaining balance.
            $receivable = Receivable::whereKey($receivable->id)->lockForUpdate()->firstOrFail();

            app(\App\Services\PaymentMethodPolicy::class)->assertAvailable($activeOutlet ?? $receivable->warehouse?->outlet,$data->method,'collect',$data->bankAccountId,'method');
            if ($data->amount > $receivable->remaining) {
                throw ValidationException::withMessages([
                    'amount' => 'El monto supera el saldo de la cuenta por cobrar.',
                ]);
            }

            if ($data->bankAccountId !== null) {
                abort_unless(
                    BankAccount::active()->forOutlet($activeOutlet)
                        ->whereKey($data->bankAccountId)->exists(),
                    422,
                    'No hay una cuenta bancaria disponible para la sucursal activa.'
                );
            }

            $threshold = $this->threshold();
            $pending = $threshold > 0 && $data->amount > $threshold;

            $key=$data->idempotencyKey ? 'receivable-payment:'.$receivable->id.':'.$data->idempotencyKey : null; if($key){$row=\Illuminate\Support\Facades\DB::table('idempotency_keys')->where('key',$key)->lockForUpdate()->first(); if($row){$prev=ReceivablePayment::find(json_decode($row->response,true)['payment_id']??null); if($prev)return $prev;}}
            $payment = ReceivablePayment::create([
                'receivable_id' => $receivable->id,
                'paid_at' => $data->paidAt,
                'amount' => $data->amount,
                'method' => $data->method,
                'bank_account_id' => $data->bankAccountId,
                'note' => $data->note,
                'user_id' => $actor->id,
                'approval_status' => $pending
                    ? PaymentApprovalStatus::Pending->value
                    : PaymentApprovalStatus::Approved->value,
            ]);

            if($key) \Illuminate\Support\Facades\DB::table('idempotency_keys')->insertOrIgnore(['scope'=>'receivable_payment','key'=>$key,'request_hash'=>hash('sha256',json_encode([$data->amount,$data->paidAt,$data->method])),'status'=>'completed','response'=>json_encode(['payment_id'=>$payment->id]),'created_at'=>now(),'updated_at'=>now()]);
            if ($pending) {
                $this->auditLogService->log(
                    event: 'receivable_payment.pending',
                    module: 'receivables',
                    auditable: $payment,
                    description: "Pago de cuenta por cobrar {$receivable->invoice} en espera de aprobación",
                    after: ['approval_status' => PaymentApprovalStatus::Pending->value, 'amount' => $data->amount],
                );

                return $payment;
            }

            $this->ledger->record(['idempotency_key'=>$key ?: 'receivable-payment:'.$payment->id,'account_type'=>$data->bankAccountId?'bank':'cash','account_id'=>$data->bankAccountId,'warehouse_id'=>$receivable->warehouse_id??null,'document_type'=>'receivable_payment','document_id'=>$payment->id,'amount_cents'=>(int)round($data->amount*100),'method'=>$data->method,'reference'=>$data->note,'created_by'=>$actor->id,'due_date'=>$receivable->due_date]);
            $this->applyToReceivable($receivable);
            return $payment;
        });
    }

    public function approve(ReceivablePayment $payment, User $actor, ?string $note = null): ReceivablePayment
    {
        return DB::transaction(function () use ($payment, $actor, $note): ReceivablePayment {
            $payment=ReceivablePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail(); if(($payment->approval_status->value??$payment->approval_status)!=='pending') throw ValidationException::withMessages(['status'=>'Solo pago pendiente se aprueba.']); $receivable = Receivable::whereKey($payment->receivable_id)->lockForUpdate()->firstOrFail();

            if ($payment->amount + $this->appliedSum($receivable) > $receivable->total + 0.001) {
                throw ValidationException::withMessages([
                    'amount' => 'El total del pago supera la cuenta por cobrar.',
                ]);
            }

            $payment->update([
                'approval_status' => PaymentApprovalStatus::Approved->value,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'approval_note' => $note,
            ]);

            $this->ledger->record(['idempotency_key'=>'receivable-payment-approved:'.$payment->id,'account_type'=>'cash','warehouse_id'=>$receivable->warehouse_id??null,'document_type'=>'receivable_payment','document_id'=>$payment->id,'amount_cents'=>(int)round($payment->amount*100),'method'=>$payment->method??null,'created_by'=>$actor->id,'due_date'=>$receivable->due_date]); $this->applyToReceivable($receivable->refresh());

            $this->auditLogService->log(
                event: 'receivable_payment.approved',
                module: 'receivables',
                auditable: $payment,
                description: "Pago de cuenta por cobrar {$receivable->invoice} se aprobó",
                after: ['approval_status' => PaymentApprovalStatus::Approved->value],
            );

            return $payment->refresh();
        });
    }

    public function deny(ReceivablePayment $payment, User $actor, ?string $note = null): ReceivablePayment
    {
        return DB::transaction(function () use ($payment, $actor, $note): ReceivablePayment {
            $payment=ReceivablePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail(); if(($payment->approval_status->value??$payment->approval_status)!=='pending') throw ValidationException::withMessages(['status'=>'Solo pago pendiente se rechaza.']); $payment->update([
                'approval_status' => PaymentApprovalStatus::Denied->value,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'approval_note' => $note,
            ]);

            $this->applyToReceivable(Receivable::find($payment->receivable_id));

            $this->auditLogService->log(
                event: 'receivable_payment.denied',
                module: 'receivables',
                auditable: $payment,
                description: "Pago de cuenta por cobrar {$payment->receivable->invoice} se rechazó",
                after: ['approval_status' => PaymentApprovalStatus::Denied->value],
                meta: ['note' => $note],
            );

            return $payment->refresh();
        });
    }

    /**
     * Recomputes the receivable balance from applied payments only, then syncs its status.
     */
    private function applyToReceivable(?Receivable $receivable): void
    {
        if (! $receivable) {
            return;
        }

        $paid = $this->appliedSum($receivable);
        $receivable->paid = $paid;

        $remaining = max(0, ($receivable->total ?? 0) - $paid);
        $receivable->status = $remaining <= 0
            ? PaymentStatus::Paid->value
            : ($paid > 0 ? PaymentStatus::Partial->value : PaymentStatus::Unpaid->value);

        if ($receivable->status !== PaymentStatus::Paid && $receivable->due_date && now()->gt($receivable->due_date)) {
            $receivable->status = PaymentStatus::Overdue->value;
        }

        $receivable->save();

        if ($receivable->transaction) {
            $receivable->transaction->update([
                'payment_status' => $receivable->status === PaymentStatus::Paid
                    ? PaymentStatus::Paid->value
                    : PaymentStatus::Unpaid->value,
            ]);
        }
    }

    private function appliedSum(Receivable $receivable): float
    {
        return round(
            ReceivablePayment::where('receivable_id', $receivable->id)->applied()->sum('amount'),
            2
        );
    }

    private function threshold(): float
    {
        return (float) Setting::get('receivable_payment_approval_threshold', 0);
    }
}
