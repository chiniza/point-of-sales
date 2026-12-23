<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Services\CashierShiftService;
use App\Services\LoyaltyService;
use App\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Canje de cupón por código tecleado/escaneado en el POS.
 *
 * El select de cupones elegibles solo aparece con cliente miembro y
 * cupones vigentes; el cajero también recibe códigos en papel/WhatsApp.
 * Aquí el servidor resuelve el código (único) y valida dueño, sucursal,
 * vigencia, uso y compra mínima contra el carrito actual, devolviendo
 * el motivo exacto si no aplica. Al aplicar, el POS manda el id por el
 * flujo existente y preview/checkout revalidan en servidor.
 */
class PosVoucherController extends Controller
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
    ) {}

    public function validateCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
        ]);

        $code = trim($validated['code']);
        $voucher = CustomerVoucher::query()
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->first();

        if (! $voucher) {
            return $this->reject('Cupón no encontrado: revisa el código.');
        }
        if ($voucher->is_used) {
            return $this->reject('Este cupón ya fue canjeado.');
        }
        if (! $voucher->is_active) {
            return $this->reject('Este cupón está desactivado.');
        }
        if ($voucher->starts_at && $voucher->starts_at->isFuture()) {
            return $this->reject('Este cupón aún no entra en vigencia (desde '.$voucher->starts_at->format('d/m/Y').').');
        }
        if ($voucher->expires_at && $voucher->expires_at->isPast()) {
            return $this->reject('Este cupón venció el '.$voucher->expires_at->format('d/m/Y').'.');
        }

        $customer = isset($validated['customer_id'])
            ? Customer::find($validated['customer_id'])
            : null;

        if (! $customer) {
            return $this->reject('Selecciona primero al cliente dueño del cupón.');
        }
        if ((int) $voucher->customer_id !== (int) $customer->id) {
            return $this->reject('Este cupón pertenece a otro cliente.');
        }

        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->loadMissing('warehouse.outlet');
        $outlet = $activeShift?->warehouse?->outlet;

        if ($voucher->outlet_id && (! $outlet || (int) $voucher->outlet_id !== (int) $outlet->id)) {
            return $this->reject('Este cupón no aplica en esta sucursal.');
        }

        $carts = Cart::with('product.category')
            ->where('cashier_id', $request->user()->id)
            ->active()
            ->latest()
            ->get();
        $pricingPreview = $this->pricingService->previewCart($carts, $customer, null, $outlet);
        $subtotalAfterPromo = max(0, (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0));

        if ($subtotalAfterPromo < (int) $voucher->minimum_order) {
            return $this->reject(
                'Compra mínima de $'.number_format((int) $voucher->minimum_order).' para este cupón; el carrito va en $'.number_format($subtotalAfterPromo).'.'
            );
        }

        // Misma validación que usa preview/checkout: si aquí pasa, allá aplica.
        if (! $this->loyaltyService->validateVoucher($customer, $voucher, $subtotalAfterPromo, null, $outlet)) {
            return $this->reject('Este cupón no aplica a esta compra.');
        }

        return response()->json([
            'success' => true,
            'data' => [
                'voucher' => $this->loyaltyService->serializeVoucher($voucher),
                'discount' => $this->loyaltyService->calculateVoucherDiscount($voucher, $subtotalAfterPromo),
                'subtotal_after_promo' => $subtotalAfterPromo,
            ],
        ]);
    }

    private function reject(string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => ['code' => [$message]],
        ], 422);
    }
}
