<?php

namespace App\Actions\Payables;

use App\Data\Payables\PayPayableData;
use App\Enums\PayableStatus;
use App\Models\BankAccount;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\PayablePayment;
use App\Models\User;
use App\Services\MoneyLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a payment against a supplier payable within a locked database transaction.
 */
class PayPayableAction
{
 public function __construct(private MoneyLedgerService $ledger) {}
    public function execute(Payable $payable, PayPayableData $data, User $actor, ?Outlet $activeOutlet): Payable
    {
        return DB::transaction(function () use ($payable, $data, $actor, $activeOutlet): Payable {
            // Lock the payable row so concurrent payments cannot double-apply past the remaining balance.
            $payable = Payable::whereKey($payable->id)->lockForUpdate()->firstOrFail();

            app(\App\Services\PaymentMethodPolicy::class)->assertAvailable($activeOutlet ?? $payable->warehouse?->outlet,$data->method,'pay',$data->bankAccountId,'method');
            if ($data->amount > $payable->remaining) {
                throw ValidationException::withMessages([
                    'amount' => 'El monto supera el saldo de la cuenta por pagar.',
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

            $key=$data->idempotencyKey ? 'payable-payment:'.$payable->id.':'.$data->idempotencyKey : 'payable-payment:'.\Illuminate\Support\Str::uuid(); if($data->idempotencyKey && \Illuminate\Support\Facades\DB::table('idempotency_keys')->where('key',$key)->lockForUpdate()->exists()) return $payable;
            $entry=$this->ledger->record(['idempotency_key'=>$key,'account_type'=>$data->bankAccountId?'bank':'cash','account_id'=>$data->bankAccountId,'warehouse_id'=>$payable->warehouse_id??null,'document_type'=>'payable_payment','document_id'=>$payable->id,'amount_cents'=>-(int)round($data->amount*100),'method'=>$data->method,'reference'=>$data->note,'created_by'=>$actor->id,'due_date'=>$payable->due_date]);
            if (!$entry->wasRecentlyCreated) return $payable;
            if($data->idempotencyKey) \Illuminate\Support\Facades\DB::table('idempotency_keys')->insertOrIgnore(['scope'=>'payable_payment','key'=>$key,'request_hash'=>hash('sha256',json_encode([$data->amount,$data->paidAt,$data->method])),'status'=>'completed','response'=>json_encode(['payable_id'=>$payable->id]),'created_at'=>now(),'updated_at'=>now()]);
            PayablePayment::create([
                'payable_id' => $payable->id,
                'paid_at' => $data->paidAt,
                'amount' => $data->amount,
                'method' => $data->method,
                'bank_account_id' => $data->bankAccountId,
                'note' => $data->note,
                'user_id' => $actor->id,
            ]);

            $payable->paid = ($payable->paid ?? 0) + $data->amount;
            $remaining = max(0, ($payable->total ?? 0) - ($payable->paid ?? 0));
            $payable->status = $remaining <= 0 ? PayableStatus::Paid->value : PayableStatus::Partial->value;
            if ($payable->status !== PayableStatus::Paid && $payable->due_date && now()->gt($payable->due_date)) {
                $payable->status = PayableStatus::Overdue->value;
            }
            $payable->save();

            return $payable;
        });
    }
}
