<?php

namespace App\Http\Controllers\Api\V1\Pos;

use App\Http\Controllers\Api\V1\Pos\Concerns\HandlesPosCheckout;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\SyncTransactionsRequest;
use App\Http\Traits\ApiResponder;
use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\Product;
use App\Models\Transaction;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\LoyaltyService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\PricingService;
use App\Services\UnitConversionService;
use App\Support\Checkout\CheckoutFingerprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class SyncController extends Controller
{
    use ApiResponder;
    use HandlesPosCheckout;

    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly UnitConversionService $unitConversionService,
        private readonly CheckoutService $checkoutService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
    ) {}

    public function syncTransactions(SyncTransactionsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $results = [];

        foreach ($validated['transactions'] as $index => $payload) {
            $uuid = $payload['client_uuid'];
            $fingerprint = CheckoutFingerprint::fromSyncPayload($payload);

            if ($existing = Transaction::where('client_uuid', $uuid)->first()) {
                $existingFingerprint = $existing->sync_fingerprint;

                $results[] = array_merge([
                    'client_uuid' => $uuid,
                    'status' => ($existingFingerprint && $existingFingerprint !== $fingerprint)
                        ? 'conflict'
                        : 'duplicate',
                    'transaction_id' => $existing->id,
                    'invoice' => $existing->invoice,
                ], $existingFingerprint && $existingFingerprint !== $fingerprint ? [
                    'reason' => 'El UUID ya se usó con datos diferentes.',
                ] : []);

                continue;
            }

            $response = $this->syncOne($request, $payload, $uuid, $fingerprint);

            $results[] = array_merge(['client_uuid' => $uuid], $response);
        }

        return $this->ok(['results' => $results]);
    }

    private function syncOne(Request $request, array $payload, string $uuid, string $fingerprint): array
    {
        $isPayLater = (bool) ($payload['pay_later'] ?? false);
        $user = $request->user();

        if (! $user) {
            return ['status' => 'failed', 'reason' => 'No autenticado.'];
        }

        // Carts created for this sync attempt only. Every failure path
        // below must delete them: orphan carts used to be charged again
        // by the next online sale (P0-2).
        $createdCartIds = [];

        try {
            $shift = $this->cashierShiftService->getActiveShiftForUser($user->id);

            if (! $shift) {
                return ['status' => 'failed', 'reason' => 'El turno de caja aún no se ha abierto. La transacción sin conexión sigue guardada en la cola.'];
            }

            // Preserve the branch/shift where the sale actually happened.
            // CheckoutService books stock, price list and the transaction
            // against the *active* shift, so when the offline sale belongs
            // to another branch we must not let it land here: reject it and
            // keep it queued for sync from its own branch. Same-branch
            // sales from an earlier shift are re-attributed after checkout.
            $originalShift = null;
            if (! empty($payload['cashier_shift_id'])) {
                $originalShift = CashierShift::find($payload['cashier_shift_id']);

                if (! $originalShift || (int) $originalShift->user_id !== (int) $user->id) {
                    return [
                        'status' => 'failed',
                        'code' => 'shift_mismatch',
                        'reason' => 'El turno registrado en la venta sin conexión no pertenece a este cajero. La venta sigue en cola y no se creó ninguna transacción.',
                    ];
                }
            }

            $originalWarehouseId = ! empty($payload['warehouse_id'])
                ? (int) $payload['warehouse_id']
                : ($originalShift?->warehouse_id ? (int) $originalShift->warehouse_id : null);

            if ($originalShift?->warehouse_id && ! empty($payload['warehouse_id'])
                && (int) $originalShift->warehouse_id !== (int) $payload['warehouse_id']) {
                return [
                    'status' => 'failed',
                    'code' => 'warehouse_mismatch',
                    'reason' => 'La sucursal y el turno registrados en la venta sin conexión no coinciden. La venta sigue en cola y no se creó ninguna transacción.',
                ];
            }

            if ($originalWarehouseId !== null
                && (int) ($shift->warehouse_id ?? 0) !== $originalWarehouseId) {
                return [
                    'status' => 'failed',
                    'code' => 'warehouse_mismatch',
                    'reason' => 'La venta sin conexión es de otra sucursal. Sincronízala desde esa sucursal; sigue en cola y no se creó ninguna transacción.',
                ];
            }

            $voucher = null;
            if (! empty($payload['customer_voucher_id'])) {
                $voucher = CustomerVoucher::find($payload['customer_voucher_id']);

                $voucherValid = $voucher
                    && (empty($payload['customer_id']) || (int) $voucher->customer_id === (int) $payload['customer_id'])
                    && $voucher->is_active
                    && ! $voucher->is_used
                    && (! $voucher->starts_at || $voucher->starts_at->lte(now()))
                    && (! $voucher->expires_at || $voucher->expires_at->gte(now()));

                if (! $voucherValid) {
                    return ['status' => 'failed', 'reason' => 'El cupón no es válido para esta transacción.'];
                }
            }

            $createdCarts = [];

            foreach ($payload['items'] as $item) {
                $product = Product::find($item['product_id']);

                if (! $product) {
                    $this->deleteCarts($createdCartIds);

                    return ['status' => 'failed', 'reason' => "Producto #{$item['product_id']} no se encontró."];
                }

                if ($product->is_composite) {
                    $product->load('components');
                    $sellPrice = (int) $product->components->sum(fn ($c) => $c->sell_price * (float) $c->pivot->qty);
                    $cart = Cart::create([
                        'cashier_id' => $user->id,
                        'warehouse_id' => $shift->warehouse_id,
                        'product_id' => $product->id,
                        'unit_id' => null,
                        'conversion_factor' => 1,
                        'qty' => $item['qty'],
                        'price' => $sellPrice * $item['qty'],
                    ]);
                } else {
                    $unitId = isset($item['unit_id']) ? (int) $item['unit_id'] : $product->baseUnit()?->id;
                    $pu = $product->units()->where('unit_id', $unitId)->first();
                    $conversionFactor = $pu?->pivot->conversion_factor ?? 1;
                    $sellPrice = $this->unitConversionService->getSellPrice($product, $unitId);

                    $cart = Cart::create([
                        'cashier_id' => $user->id,
                        'warehouse_id' => $shift->warehouse_id,
                        'product_id' => $product->id,
                        'unit_id' => $unitId,
                        'conversion_factor' => $conversionFactor,
                        'qty' => $item['qty'],
                        'price' => $sellPrice * $item['qty'],
                    ]);
                }

                $createdCartIds[] = $cart->id;
                $createdCarts[] = $cart;
            }

            $offlineMethod = in_array($payload['payment_method'] ?? 'cash', ['cash', 'card', 'bank_transfer', 'mercado_pago'], true)
                ? ($payload['payment_method'] ?? 'cash')
                : 'cash';

            // Split payment offline: tenders dari antrean offline diteruskan apa
            // adanya ke checkout online; `CheckoutService` menormalisasi dan
            // menandai transaksi `split` bila tenders > 1.
            $tenders = ! $isPayLater && ! empty($payload['tenders'])
                ? array_values(array_map(fn (array $tender) => array_filter([
                    'method' => $tender['method'],
                    'amount' => (int) ($tender['amount'] ?? 0),
                    'cash_received' => isset($tender['cash_received']) ? (int) $tender['cash_received'] : null,
                    'bank_account_id' => isset($tender['bank_account_id']) ? (int) $tender['bank_account_id'] : null,
                    'payment_reference' => isset($tender['payment_reference']) ? trim((string) $tender['payment_reference']) ?: null : null,
                ], fn ($value) => $value !== null), $payload['tenders']))
                : [];

            // Money was already collected offline. If the server-recalculated
            // total no longer matches what was charged, reject explicitly
            // instead of silently rewriting tenders or booking a different
            // card/transfer amount. No transaction is created, the carts are
            // cleaned and the client_uuid stays free, so an explicit
            // adjustment + retry cannot duplicate the sale.
            $paymentMismatch = $this->paymentMismatch($payload, $createdCarts, $shift, $voucher, $tenders, $offlineMethod, $isPayLater);
            if ($paymentMismatch !== null) {
                $this->deleteCarts($createdCartIds);

                return $paymentMismatch;
            }

            $checkoutRequest = new Request(array_filter([
                'customer_id' => $payload['customer_id'] ?? null,
                'salesperson_id' => $payload['salesperson_id'] ?? null,
                'customer_voucher_id' => $payload['customer_voucher_id'] ?? null,
                'discount' => $payload['discount'] ?? 0,
                'discount_reason' => $payload['discount_reason'] ?? null,
                // Local delivery is recorded but never charged: CheckoutService
                // zeroes shipping_cost in the total for delivery_type=local and
                // keeps the amount in delivery_shipping_cost. Parcel adds it.
                'shipping_cost' => $payload['shipping_cost'] ?? 0,
                'courier' => $payload['courier'] ?? null,
                'delivery_type' => $payload['delivery_type'] ?? null,
                'recipient_name' => $payload['recipient_name'] ?? null,
                'recipient_phone' => $payload['recipient_phone'] ?? null,
                'delivery_street' => $payload['delivery_street'] ?? null,
                'delivery_colonia' => $payload['delivery_colonia'] ?? null,
                'delivery_municipio' => $payload['delivery_municipio'] ?? null,
                'delivery_estado' => $payload['delivery_estado'] ?? null,
                'delivery_cp' => $payload['delivery_cp'] ?? null,
                'tracking_number' => $payload['tracking_number'] ?? null,
                'redeem_points' => $payload['redeem_points'] ?? 0,
                'cash' => $payload['cash'] ?? null,
                'payment_method' => $isPayLater
                    ? 'pay_later'
                    : ($tenders !== []
                        ? ($payload['payment_method'] ?? 'cash')
                        : $offlineMethod),
                'tenders' => $tenders !== [] ? $tenders : null,
                'bank_account_id' => $payload['bank_account_id'] ?? null,
                'payment_reference' => $payload['payment_reference'] ?? null,
                'due_date' => $isPayLater ? ($payload['due_date'] ?? null) : null,
                'order_type' => $payload['order_type'] ?? null,
                'note' => $payload['note'] ?? null,
                'client_uuid' => $uuid,
                'sync_fingerprint' => $fingerprint,
                'only_cart_ids' => $createdCartIds,
            ], fn ($value) => $value !== null));

            $checkoutRequest->setUserResolver(fn () => $user);

            try {
                $response = $this->checkout($checkoutRequest, app(PaymentGatewayManager::class));
            } catch (UniqueConstraintViolationException $e) {
                // Checkout rolled back, so the carts created above survive
                // unless we delete them here.
                $this->deleteCarts($createdCartIds);

                $existing = Transaction::where('client_uuid', $uuid)->first();

                if (! $existing) {
                    report($e);

                    return ['status' => 'failed', 'reason' => 'La sincronización falló: la transacción no se puede completar.'];
                }

                return [
                    'status' => ($existing->sync_fingerprint && $existing->sync_fingerprint !== $fingerprint)
                        ? 'conflict'
                        : 'duplicate',
                    'transaction_id' => $existing->id,
                    'invoice' => $existing->invoice,
                ] + (($existing->sync_fingerprint && $existing->sync_fingerprint !== $fingerprint) ? [
                    'reason' => 'El UUID ya se usó con datos diferentes.',
                ] : []);
            }

            $json = json_decode($response->getContent(), true);

            if ($response->isSuccessful()) {
                $transactionId = data_get($json, 'data.id');
                $transaction = $transactionId ? Transaction::find($transactionId) : null;
                $soldAtIgnored = false;

                if ($transaction) {
                    $soldAtIgnored = $this->preserveSaleShiftAndDate($transaction, $originalShift, $payload['sold_at'] ?? null);
                    $transaction->refresh();
                }

                return array_filter([
                    'status' => $response->getStatusCode() === 202 ? 'pending_approval' : 'synced',
                    'transaction_id' => $transactionId,
                    'invoice' => data_get($json, 'data.invoice'),
                    'grand_total' => (int) data_get($json, 'data.grand_total', 0),
                    'warehouse_id' => $transaction?->warehouse_id,
                    'cashier_shift_id' => $transaction?->cashier_shift_id,
                    'sold_at' => $transaction?->created_at?->toIso8601String(),
                    'sold_at_ignored' => $soldAtIgnored ?: null,
                ], fn ($value) => $value !== null);
            }

            $this->deleteCarts($createdCartIds);

            $errors = data_get($json, 'errors');
            $isPaymentMismatch = is_array($errors)
                && (isset($errors['tenders']) || isset($errors['cash'])
                    || collect(array_keys($errors))->contains(fn ($key) => str_starts_with((string) $key, 'tenders.')));

            return array_filter([
                'status' => 'failed',
                'code' => $isPaymentMismatch ? 'payment_mismatch' : null,
                'reason' => $this->firstErrorMessage($errors)
                    ?? data_get($json, 'message', 'El pago falló.'),
            ], fn ($value) => $value !== null);
        } catch (ValidationException $e) {
            $this->deleteCarts($createdCartIds);

            $errors = $e->errors();
            $isPaymentMismatch = isset($errors['tenders']) || isset($errors['cash'])
                || collect(array_keys($errors))->contains(fn ($key) => str_starts_with((string) $key, 'tenders.'));

            return array_filter([
                'status' => 'failed',
                'code' => $isPaymentMismatch ? 'payment_mismatch' : null,
                'reason' => $this->firstErrorMessage($errors) ?? $e->getMessage(),
            ], fn ($value) => $value !== null);
        } catch (\Throwable $e) {
            $this->deleteCarts($createdCartIds);
            report($e);

            return ['status' => 'failed', 'reason' => $e->getMessage()];
        }
    }

    /**
     * Explicit rejection when the amount already collected offline does not
     * match the server-recalculated total. Returns null when payment is
     * consistent (or pay-later, where nothing was collected).
     */
    private function paymentMismatch(
        array $payload,
        array $createdCarts,
        CashierShift $shift,
        ?CustomerVoucher $voucher,
        array $tenders,
        string $offlineMethod,
        bool $isPayLater,
    ): ?array {
        if ($isPayLater) {
            return null;
        }

        $expectedTotal = $this->expectedGrandTotal($payload, $createdCarts, $shift, $voucher);

        if ($tenders !== []) {
            $tenderTotal = (int) collect($tenders)->sum('amount');

            if ($tenderTotal !== $expectedTotal) {
                return [
                    'status' => 'failed',
                    'code' => 'payment_mismatch',
                    'expected_total' => $expectedTotal,
                    'tender_total' => $tenderTotal,
                    'reason' => "Los pagos registrados sin conexión (\${$tenderTotal}) no coinciden con el total recalculado en el servidor (\${$expectedTotal}). La venta sigue en cola; ajusta el cobro o el precio y reintenta. No se creó ninguna transacción.",
                ];
            }

            return null;
        }

        if ($offlineMethod === 'cash') {
            $cash = isset($payload['cash']) ? (int) $payload['cash'] : null;

            if ($cash !== null && $cash < $expectedTotal) {
                return [
                    'status' => 'failed',
                    'code' => 'payment_mismatch',
                    'expected_total' => $expectedTotal,
                    'tender_total' => $cash,
                    'reason' => "El efectivo registrado sin conexión (\${$cash}) es menor que el total recalculado en el servidor (\${$expectedTotal}). La venta sigue en cola; ajusta el cobro o el precio y reintenta. No se creó ninguna transacción.",
                ];
            }

            return null;
        }

        // Single card/transfer/Mercado Pago charge: the amount charged
        // offline is the client grand_total, when the client sent it.
        if (isset($payload['grand_total']) && (int) $payload['grand_total'] !== $expectedTotal) {
            $chargedTotal = (int) $payload['grand_total'];

            return [
                'status' => 'failed',
                'code' => 'payment_mismatch',
                'expected_total' => $expectedTotal,
                'tender_total' => $chargedTotal,
                'reason' => "El monto cobrado sin conexión (\${$chargedTotal}) no coincide con el total recalculado en el servidor (\${$expectedTotal}). La venta sigue en cola; ajusta el cobro o el precio y reintenta. No se creó ninguna transacción.",
            ];
        }

        return null;
    }

    /**
     * Server total for the carts just created, using the same pricing
     * services and inputs CheckoutService will use (local delivery shipping
     * excluded from the total, parcel included).
     */
    private function expectedGrandTotal(
        array $payload,
        array $createdCarts,
        CashierShift $shift,
        ?CustomerVoucher $voucher,
    ): int {
        $shift->loadMissing('warehouse.outlet');
        $outlet = $shift->warehouse?->outlet;
        $customer = ! empty($payload['customer_id'])
            ? Customer::find($payload['customer_id'])
            : null;

        $pricingPreview = $this->pricingService->previewCart($createdCarts, $customer, null, $outlet);
        $checkoutPreview = $this->loyaltyService->previewCheckout(
            $pricingPreview,
            $customer,
            [
                'manual_discount' => max(0, (int) ($payload['discount'] ?? 0)),
                'shipping_cost' => ($payload['delivery_type'] ?? null) === 'local'
                    ? 0
                    : max(0, (int) ($payload['shipping_cost'] ?? 0)),
                'redeem_points' => max(0, (int) ($payload['redeem_points'] ?? 0)),
                'voucher' => $voucher,
            ],
            null,
            $outlet,
        );

        return (int) data_get($checkoutPreview, 'summary.grand_total', 0);
    }

    /**
     * Re-attribute a same-branch sale to its original shift and sale date.
     * Branch was already verified to match the active shift, so stock and
     * outlet booked by checkout stay correct. Returns true when a future
     * sold_at was ignored (client clock skew) instead of applied.
     */
    private function preserveSaleShiftAndDate(Transaction $transaction, ?CashierShift $originalShift, ?string $soldAt): bool
    {
        $updates = [];

        if ($originalShift
            && (int) $transaction->cashier_shift_id !== (int) $originalShift->id
            && (! $originalShift->warehouse_id
                || (int) $originalShift->warehouse_id === (int) $transaction->warehouse_id)) {
            $updates['cashier_shift_id'] = $originalShift->id;
        }

        $soldAtIgnored = false;
        if ($soldAt) {
            $parsed = Carbon::parse($soldAt);

            if ($parsed->gt(now()->addMinutes(5))) {
                $soldAtIgnored = true;
            } elseif (! $transaction->created_at?->equalTo($parsed)) {
                $updates['created_at'] = $parsed;
            }
        }

        if ($updates !== []) {
            $transaction->forceFill($updates)->save();
        }

        return $soldAtIgnored;
    }

    private function firstErrorMessage(mixed $errors): ?string
    {
        if (! is_array($errors)) {
            return null;
        }

        foreach ($errors as $messages) {
            foreach ((array) $messages as $message) {
                if (is_string($message) && $message !== '') {
                    return $message;
                }
            }
        }

        return null;
    }

    private function deleteCarts(array $ids): void
    {
        if ($ids !== []) {
            Cart::whereIn('id', $ids)->delete();
        }
    }
}
