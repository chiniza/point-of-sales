<?php

namespace App\Http\Controllers\Api\V1\Pos\Concerns;

use App\Http\Requests\Pos\CheckoutRequest;
use App\Http\Resources\TransactionResource;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DiscountApprovalLog;
use App\Models\PaymentSetting;
use App\Models\TransactionTender;
use App\Services\Payments\PaymentGatewayManager;
use App\Support\Checkout\CheckoutContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait HandlesPosCheckout
{
    public function checkout(Request $request, PaymentGatewayManager $paymentGatewayManager): JsonResponse
    {
        $validated = Validator::make(
            $request->all(),
            (new CheckoutRequest)->rules(),
            (new CheckoutRequest)->messages(),
            (new CheckoutRequest)->attributes(),
        )->validate();

        return $this->performCheckout($request, $paymentGatewayManager, $validated);
    }

    protected function performCheckout(Request $request, PaymentGatewayManager $paymentGatewayManager, array $validated): JsonResponse
    {
        $paymentMethod = $validated['payment_method'] ?? 'cash';
        $isPayLater = $paymentMethod === 'pay_later';
        $tenderInput = $validated['tenders'] ?? [];
        $useTenders = ! $isPayLater && $tenderInput !== [];
        // Saat tenders aktif, metode pembayaran dihitung dari tenders oleh
        // CheckoutService — jangan paksa gateway dari payment_method.
        $paymentGateway = ! $isPayLater && ! $useTenders && $paymentMethod !== 'cash'
            ? $paymentMethod
            : null;
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->load('warehouse.outlet');
        $outlet = $activeShift?->warehouse?->outlet;

        if ($isPayLater && ! $request->filled('due_date')) {
            return $this->error('Fecha de vencimiento debe completarse para la nota de mercancía.', 422);
        }


        $isCashPayment = ! $paymentGateway && ! $isPayLater && ! $useTenders;
        $cashAmount = $isCashPayment ? max(0, (int) $validated['cash'] ?? 0) : 0;
        $customer = isset($validated['customer_id']) ? Customer::find($validated['customer_id']) : null;
        $voucher = isset($validated['customer_voucher_id']) ? CustomerVoucher::find($validated['customer_voucher_id']) : null;
        $manualDiscount = max(0, (int) ($validated['discount'] ?? 0));

        $context = new CheckoutContext(
            userId: $request->user()->id,
            customer: $customer,
            voucher: $voucher,
            manualDiscount: $manualDiscount,
            shippingCost: max(0, (int) ($validated['shipping_cost'] ?? 0)),
            courier: $validated['courier'] ?? null,
            delivery: collect($validated)->only(['delivery_type','recipient_name','recipient_phone','delivery_street','delivery_colonia','delivery_municipio','delivery_estado','delivery_cp','tracking_number'])->all(),
            requestedRedeemPoints: max(0, (int) ($validated['redeem_points'] ?? 0)),
            isPayLater: $isPayLater,
            dueDate: $validated['due_date'] ?? null,
            orderType: $validated['order_type'] ?? null,
            note: isset($validated['note']) ? trim($validated['note']) ?: null : null,
            customerNpwp: $validated['customer_npwp'] ?? null,
            isCashPayment: $isCashPayment,
            cashAmount: $cashAmount,
            paymentGateway: $paymentGateway,
            useTenders: $useTenders,
            tenderInput: $tenderInput,
            outlet: $outlet,
            bankAccountId: $validated['bank_account_id'] ?? null,
            clientUuid: $validated['client_uuid'] ?? null,
            syncFingerprint: $validated['sync_fingerprint'] ?? null,
            onlyCartIds: array_map('intval', (array) $request->input('only_cart_ids', [])) ?: null,
            salespersonId: isset($validated['salesperson_id']) ? (int) $validated['salesperson_id'] : null,
            discountReason: isset($validated['discount_reason']) ? trim((string) $validated['discount_reason']) ?: null : null,
            paymentReference: isset($validated['payment_reference']) ? trim((string) $validated['payment_reference']) ?: null : null,
        );

        try {
            $result = $this->checkoutService->execute($context);
            $transaction = $result->transaction;
        } catch (ValidationException $e) {
            return $this->validationError($e->errors(), $e->getMessage());
        } catch (HttpException $e) {
            if ($e->getMessage() === 'Carrito vacío.') {
                return $this->error('Carrito vacío.', 422);
            }

            throw $e;
        }

        // El estado de aprobación lo decide CheckoutService ANTES de
        // cobrar (tope/autorización previa, P0-7). No re-evaluar aquí con
        // Transaction::needsDiscountApproval(): su umbral (>=) no coincide
        // con el del servicio (> tope) y re-marcaba pending_approval una
        // venta ya cobrada con descuento exactamente en el tope.
        if ($result->needsDiscountApproval) {
            $transaction->update([
                'discount_approval_status' => 'pending',
                'payment_status' => 'pending_approval',
            ]);

            DiscountApprovalLog::create([
                'transaction_id' => $transaction->id,
                'cashier_id' => $request->user()->id,
                'requested_discount' => $result->appliedManualDiscount,
                'status' => 'pending',
            ]);

            return $this->ok(
                new TransactionResource($transaction->load('details.product', 'customer', 'cashier', 'tenders')),
                'Transacción en espera de aprobación del supervisor.',
                202
            );
        }

        $resource = new TransactionResource($transaction->load('details.product', 'customer', 'cashier', 'warehouse', 'tenders'));


        return $this->created(
            $resource,
            'Transacción correcta'
        );
    }
}
