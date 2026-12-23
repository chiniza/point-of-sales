<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\BankAccount;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\TransactionTender;
use Illuminate\Validation\ValidationException;

class TransactionTenderService
{
    public const METHODS = [
        TransactionTender::METHOD_CASH,
        TransactionTender::METHOD_CARD,
        TransactionTender::METHOD_BANK_TRANSFER,
        TransactionTender::METHOD_MERCADO_PAGO,
    ];

    public const GATEWAY_METHODS = [];

    public function __construct(private readonly PaymentSetting $paymentSetting) {}

    /**
     * @param  array<int, array<string, mixed>>  $input
     * @param  array<int, array<string, mixed>>  $normalized
     */
    public function normalize(array $input, int $grandTotal, bool $allowEmpty = true, ?Outlet $outlet = null): array
    {
        if (empty($input)) {
            if ($allowEmpty) {
                return [];
            }

            throw ValidationException::withMessages([
                'tenders' => 'El método de pago debe completarse.',
            ]);
        }

        if (count($input) > 2) {
            throw ValidationException::withMessages([
                'tenders' => 'Se permiten máximo dos métodos de pago.',
            ]);
        }

        $normalized = [];
        $gatewayCount = 0;
        $bankTransferCount = 0;

        foreach (array_values($input) as $index => $tender) {
            $method = strtolower(trim((string) ($tender['method'] ?? '')));

            if (! in_array($method, self::METHODS, true)) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.method" => 'Método de pago no es válido.',
                ]);
            }

            if (in_array($method, self::GATEWAY_METHODS, true)) {
                $gatewayCount++;
            }

            if ($method === TransactionTender::METHOD_BANK_TRANSFER) {
                $bankTransferCount++;
            }

            $amount = (int) ($tender['amount'] ?? 0);

            if ($amount < 1) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.amount" => 'El monto del pago debe ser mayor que cero.',
                ]);
            }

            $cashReceived = null;
            $change = 0;

            if ($method === TransactionTender::METHOD_CASH) {
                $cashReceived = isset($tender['cash_received'])
                    ? max(0, (int) $tender['cash_received'])
                    : $amount;

                if ($cashReceived < $amount) {
                    throw ValidationException::withMessages([
                        "tenders.{$index}.cash_received" => 'El efectivo es menor que el monto del pago.',
                    ]);
                }

                $change = $cashReceived - $amount;
            } elseif (isset($tender['cash_received']) && (int) $tender['cash_received'] > 0) {
                throw ValidationException::withMessages([
                    "tenders.{$index}.cash_received" => 'El monto recibido solo aplica para pagos en efectivo.',
                ]);
            }

            $bankAccountId = null;

            if ($method === TransactionTender::METHOD_BANK_TRANSFER) {
                $bankAccountId = $tender['bank_account_id'] ?? null;

                $account = $bankAccountId
                    ? BankAccount::where('id', $bankAccountId)->active()->forOutlet($outlet)->first()
                    : null;

                if (! $account) {
                    throw ValidationException::withMessages([
                        "tenders.{$index}.bank_account_id" => 'La cuenta de destino de la transferencia debe seleccionarse.',
                    ]);
                }

                $bankAccountId = $account->id;
            }

            $reference = trim((string) ($tender['payment_reference'] ?? '')) ?: null;
            if ($method === TransactionTender::METHOD_CASH && $reference !== null) {
                throw ValidationException::withMessages(["tenders.{$index}.payment_reference" => 'La referencia solo aplica a tarjeta, transferencia o Mercado Pago.']);
            }
            if ($reference !== null && ! preg_match('/^[A-Za-z0-9._:\/-]{3,100}$/', $reference)) {
                throw ValidationException::withMessages(["tenders.{$index}.payment_reference" => 'Referencia de pago inválida.']);
            }
            app(PaymentMethodPolicy::class)->assertAvailable($outlet,$method,'collect',$bankAccountId,"tenders.{$index}.method");
            $normalized[] = [
                'method' => $method,
                'amount' => $amount,
                'cash_received' => $cashReceived,
                'change' => $change,
                'bank_account_id' => $bankAccountId,
                'payment_reference' => $reference,
                'payment_status' => TransactionTender::STATUS_PAID,
            ];
        }

        if ($gatewayCount > 1) {
            throw ValidationException::withMessages([
                'tenders' => 'Solo se permite un pago por pasarela por transacción.',
            ]);
        }

        if ($bankTransferCount > 1) {
            throw ValidationException::withMessages([
                'tenders' => 'Solo se permite una transferencia bancaria por transacción.',
            ]);
        }

        $refs = array_filter(array_column($normalized, 'payment_reference'));
        if (count($refs) !== count(array_unique(array_map('strtolower', $refs)))) {
            throw ValidationException::withMessages(['tenders' => 'Referencia de pago duplicada en la misma venta.']);
        }
        $total = array_sum(array_column($normalized, 'amount'));

        if ($total !== $grandTotal) {
            throw ValidationException::withMessages([
                'tenders' => 'El monto del pago debe ser igual al total de la transacción.',
            ]);
        }

        foreach ($normalized as $tender) {
            if (in_array($tender['method'], self::GATEWAY_METHODS, true)) {
                $gateway = $tender['method'] === TransactionTender::METHOD_QRIS
                     ? $this->resolveQrisGateway($outlet)
                    : $tender['method'];

                if (! $gateway || ! $this->setting($outlet)->isGatewayReady($gateway)) {
                    throw ValidationException::withMessages([
                        'tenders' => 'La pasarela de pago aún no está configurada.',
                    ]);
                }
            }
        }

        return $normalized;
    }

    /**
     * Aggregate tender statuses into a parent transaction status.
     *
     * @param  iterable<App\Models\TransactionTender>  $tenders
     */
    public function aggregateStatus(iterable $tenders): string
    {
        $statuses = [];

        foreach ($tenders as $tender) {
            $status = is_array($tender)
                ? ($tender['payment_status'] ?? null)
                : $tender->payment_status;

            $statuses[] = $status instanceof PaymentStatus
                ? $status
                : PaymentStatus::tryFrom((string) $status);
        }

        if (in_array(PaymentStatus::Failed, $statuses, true)) {
            return PaymentStatus::Failed->value;
        }

        if (in_array(PaymentStatus::Pending, $statuses, true)) {
            return PaymentStatus::Pending->value;
        }

        return PaymentStatus::Paid->value;
    }

    public function resolveQrisGateway(?Outlet $outlet = null): ?string
    {
        if ($this->setting($outlet)->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS)) {
            return PaymentSetting::GATEWAY_MIDTRANS;
        }

        if ($this->setting($outlet)->isGatewayReady(PaymentSetting::GATEWAY_XENDIT)) {
            return PaymentSetting::GATEWAY_XENDIT;
        }

        return null;
    }

    private function setting(?Outlet $outlet = null): PaymentSetting
    {
        return PaymentSetting::forOutlet($outlet) ?? $this->paymentSetting;
    }
}
