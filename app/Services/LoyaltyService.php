<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\LoyaltyPointHistory;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public const TIER_REGULAR = 'regular';

    public const TIER_SILVER = 'silver';

    public const TIER_GOLD = 'gold';

    public const TIER_PLATINUM = 'platinum';

    public function settings(): array
    {
        return [
            'enable_earn' => Setting::getBool('loyalty_enable_earn', true),
            'enable_redeem' => Setting::getBool('loyalty_enable_redeem', true),
            'earn_rate_amount' => max(1, Setting::getInt('loyalty_earn_rate_amount', 10000)),
            'redeem_point_value' => max(1, Setting::getInt('loyalty_redeem_point_value', 100)),
            'tiers' => $this->tiers(),
        ];
    }

    public function tiers(): array
    {
        return [
            self::TIER_REGULAR => [
                'label' => 'Regular',
                'minimum_total_spent' => Setting::getInt('loyalty_tier_regular_threshold', 0),
            ],
            self::TIER_SILVER => [
                'label' => 'Plata',
                'minimum_total_spent' => Setting::getInt('loyalty_tier_silver_threshold', 500000),
            ],
            self::TIER_GOLD => [
                'label' => 'Oro',
                'minimum_total_spent' => Setting::getInt('loyalty_tier_gold_threshold', 1500000),
            ],
            self::TIER_PLATINUM => [
                'label' => 'Platino',
                'minimum_total_spent' => Setting::getInt('loyalty_tier_platinum_threshold', 3000000),
            ],
        ];
    }

    public function tierOptions(): array
    {
        return collect($this->tiers())
            ->map(fn (array $tier, string $key) => [
                'value' => $key,
                'label' => $tier['label'],
            ])
            ->values()
            ->all();
    }

    public function settingsPayload(): array
    {
        $settings = $this->settings();

        return [
            'enable_earn' => $settings['enable_earn'],
            'enable_redeem' => $settings['enable_redeem'],
            'earn_rate_amount' => $settings['earn_rate_amount'],
            'redeem_point_value' => $settings['redeem_point_value'],
            'tiers' => collect($settings['tiers'])
                ->map(fn (array $config, string $key) => [
                    'key' => $key,
                    ...$config,
                ])
                ->values()
                ->all(),
        ];
    }

    public function updateSettings(array $payload): void
    {
        Setting::setMany([
            'loyalty_enable_earn' => [
                'value' => $payload['enable_earn'] ? '1' : '0',
                'description' => 'Activar la acumulación de puntos de lealtad',
            ],
            'loyalty_enable_redeem' => [
                'value' => $payload['enable_redeem'] ? '1' : '0',
                'description' => 'Activar el canje de puntos de lealtad',
            ],
            'loyalty_earn_rate_amount' => [
                'value' => (string) $payload['earn_rate_amount'],
                'description' => 'Monto de compra para obtener 1 punto',
            ],
            'loyalty_redeem_point_value' => [
                'value' => (string) $payload['redeem_point_value'],
                'description' => 'Valor en pesos de 1 punto canjeable',
            ],
            'loyalty_tier_regular_threshold' => [
                'value' => (string) $payload['tiers'][self::TIER_REGULAR],
                'description' => 'Umbral de total de compras del nivel Regular',
            ],
            'loyalty_tier_silver_threshold' => [
                'value' => (string) $payload['tiers'][self::TIER_SILVER],
                'description' => 'Umbral de total de compras del nivel Plata',
            ],
            'loyalty_tier_gold_threshold' => [
                'value' => (string) $payload['tiers'][self::TIER_GOLD],
                'description' => 'Umbral de total de compras del nivel Oro',
            ],
            'loyalty_tier_platinum_threshold' => [
                'value' => (string) $payload['tiers'][self::TIER_PLATINUM],
                'description' => 'Umbral de total de compras del nivel Platino',
            ],
        ]);
    }

    public function ensureMembership(Customer $customer, bool $force = false): Customer
    {
        if (! $customer->is_loyalty_member && ! $force) {
            return $customer;
        }

        $payload = [
            'is_loyalty_member' => true,
            'member_code' => $customer->member_code ?: $this->generateMemberCode(),
            'loyalty_member_since' => $customer->loyalty_member_since ?: now(),
        ];

        $customer->fill($payload);

        if ($customer->isDirty()) {
            $customer->save();
        }

        return $customer->refresh();
    }

    public function issueMemberCode(): string
    {
        return $this->generateMemberCode();
    }

    public function syncTier(Customer $customer): Customer
    {
        $tiers = $this->tiers();
        $tier = self::TIER_REGULAR;
        $totalSpent = (int) $customer->loyalty_total_spent;

        foreach ($tiers as $key => $config) {
            if ($totalSpent >= (int) $config['minimum_total_spent']) {
                $tier = $key;
            }
        }

        if ($customer->loyalty_tier !== $tier) {
            $customer->forceFill(['loyalty_tier' => $tier])->save();
        }

        return $customer->refresh();
    }

    public function previewCheckout(
        array $pricingPreview,
        ?Customer $customer = null,
        array $options = [],
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): array {
        $at = $at ?? now();
        $settings = $this->settings();
        $subtotalAfterPromo = max(0, (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0));
        $manualDiscountRequested = max(0, (int) ($options['manual_discount'] ?? 0));
        $shippingCost = max(0, (int) ($options['shipping_cost'] ?? 0));
        $requestedRedeemPoints = max(0, (int) ($options['redeem_points'] ?? 0));
        $voucher = $options['voucher'] ?? null;

        $availablePoints = $customer?->is_loyalty_member ? (int) $customer->loyalty_points : 0;
        $validatedVoucher = $this->validateVoucher($customer, $voucher, $subtotalAfterPromo, $at, $outlet);
        $voucherDiscount = $validatedVoucher
            ? $this->calculateVoucherDiscount($validatedVoucher, $subtotalAfterPromo)
            : 0;

        $afterVoucher = max(0, $subtotalAfterPromo - $voucherDiscount);
        $redeemPointValue = (int) $settings['redeem_point_value'];
        $maxRedeemPoints = $settings['enable_redeem']
            ? (int) floor($afterVoucher / max(1, $redeemPointValue))
            : 0;
        $appliedRedeemPoints = $settings['enable_redeem']
            ? min($requestedRedeemPoints, $availablePoints, $maxRedeemPoints)
            : 0;
        $pointsDiscount = $appliedRedeemPoints * $redeemPointValue;

        $afterLoyalty = max(0, $afterVoucher - $pointsDiscount);
        $manualDiscountApplied = min($manualDiscountRequested, $afterLoyalty);
        $baseGrandTotal = max(0, $afterLoyalty - $manualDiscountApplied + $shippingCost);

        // IVA y base comisionable YA con descuentos: cupón, puntos y
        // descuento manual se prorratean sobre la mercancía (no sobre el
        // envío, que los descuentos no pueden tocar). Antes el IVA se
        // calculaba pre-descuento y la comisión salía baja
        // ($1,160 − $116: base $884 en vez de $900).
        $taxService = app(TaxService::class);
        $defaultTaxRate = $taxService->getDefaultRate($outlet);
        $items = data_get($pricingPreview, 'items', []);
        $productIds = collect($items)->pluck('product_id')->filter()->unique()->values();
        $productTaxes = Product::whereIn('id', $productIds)->pluck('tax_rate', 'id');
        $productTaxTypes = Product::whereIn('id', $productIds)->pluck('tax_type', 'id');
        $productObjetoImp = Product::whereIn('id', $productIds)->pluck('sat_objeto_imp', 'id');

        $afterDiscounts = max(0, $afterLoyalty - $manualDiscountApplied);
        $discountRatio = $subtotalAfterPromo > 0 ? $afterDiscounts / $subtotalAfterPromo : 0.0;

        $effectiveRate = 0;
        $taxTotalExact = 0.0;
        $commissionableBase = 0.0;
        // IVA que se SUMA al total: solo líneas con impuesto exclusivo.
        // En TMHC los precios ya traen IVA incluido (tax_type=inclusive),
        // así que su IVA solo se desglosa; sumarlo cobraría el IVA dos
        // veces y el total del POS nunca cuadraría con lo cotizado.
        $additionalTax = 0;

        $taxableLines = collect($items)
            ->filter(fn ($item) => ($item['product_id'] ?? null) && (int) ($item['line_total'] ?? 0) > 0)
            ->values();
        $allocated = 0.0;
        foreach ($taxableLines as $i => $item) {
            $pid = $item['product_id'];
            $lineTotal = (int) $item['line_total'];
            // Última línea absorbe el redondeo: la suma prorrateada es
            // exactamente lo cobrado por mercancía.
            $discounted = $i === $taxableLines->count() - 1 && $subtotalAfterPromo > 0
                ? round($afterDiscounts - $allocated, 2)
                : round($lineTotal * $discountRatio, 2);
            $allocated = round($allocated + $discounted, 2);
            $rate = (float) ($productTaxes[$pid] ?? $defaultTaxRate);
            $type = $productTaxTypes[$pid] ?? 'inclusive';
            $objetoImp = $productObjetoImp[$pid] ?: '02';

            if ($objetoImp === '01' || $objetoImp === '04') {
                // No objeto / no causa: precio completo, sin IVA que desglosar.
                $net = $discounted;
                $tax = 0.0;
            } elseif ($type !== 'inclusive') {
                $net = $discounted;
                $tax = round($net * $rate / 100, 2);
                $additionalTax += (int) round($tax);
            } else {
                $net = $rate > 0 ? round($discounted / (1 + $rate / 100), 2) : $discounted;
                $tax = round($discounted - $net, 2);
            }
            // ObjetoImp 03: el precio trae IVA pero no se desglosa; para la
            // base sin IVA sí se extrae, pero no entra al IVA del ticket.
            if ($objetoImp !== '03') {
                $taxTotalExact = round($taxTotalExact + $tax, 2);
            }
            $commissionableBase = round($commissionableBase + $net, 2);
            if ($objetoImp === '02' && $rate > $effectiveRate) {
                $effectiveRate = $rate;
            }
        }
        if ($taxableLines->isEmpty()) {
            $commissionableBase = (float) $afterDiscounts;
        }

        // El envío paquetería que captura el cajero ya es el monto final
        // (IVA incluido): su IVA se desglosa a la tasa general (16%),
        // aunque toda la mercancía sea 0% — es un servicio gravado.
        $shippingTaxExact = 0.0;
        if ($shippingCost > 0 && $defaultTaxRate > 0) {
            $shippingTaxExact = round($shippingCost - $shippingCost / (1 + $defaultTaxRate / 100), 2);
            $taxTotalExact = round($taxTotalExact + $shippingTaxExact, 2);
            if ($effectiveRate <= 0) {
                $effectiveRate = $defaultTaxRate;
            }
        }
        $taxTotal = (int) round($taxTotalExact);

        $grandTotal = $baseGrandTotal + $additionalTax;
        $pointsEarnedPreview = $this->calculateEarnPoints(
            $customer,
            max(0, $grandTotal - $shippingCost),
            $settings
        );

        return [
            'items' => data_get($pricingPreview, 'items', []),
            'applied_groups' => data_get($pricingPreview, 'applied_groups', []),
            'consumed_quantities' => data_get($pricingPreview, 'consumed_quantities', []),
            'unmatched_items' => data_get($pricingPreview, 'unmatched_items', []),
            'summary' => [
                'base_subtotal' => (int) data_get($pricingPreview, 'summary.base_subtotal', 0),
                'promo_discount_total' => (int) data_get($pricingPreview, 'summary.promo_discount_total', 0),
                'subtotal_after_promo' => $subtotalAfterPromo,
                'voucher_discount_total' => $voucherDiscount,
                'loyalty_discount_total' => $pointsDiscount,
                'manual_discount_total' => $manualDiscountApplied,
                'shipping_cost' => $shippingCost,
                'tax_total' => $taxTotal,
                'additional_tax_total' => $additionalTax,
                'tax_total_exact' => $taxTotalExact,
                'shipping_tax_total_exact' => $shippingTaxExact,
                'commissionable_base' => $commissionableBase,
                'tax_rate' => $effectiveRate ?: null,
                'grand_total' => $grandTotal,
                'available_loyalty_points' => $availablePoints,
                'requested_redeem_points' => $requestedRedeemPoints,
                'applied_redeem_points' => $appliedRedeemPoints,
                'points_value' => $redeemPointValue,
                'points_earned_preview' => $pointsEarnedPreview,
            ],
            'customer' => $customer ? [
                'id' => $customer->id,
                'is_loyalty_member' => (bool) $customer->is_loyalty_member,
                'member_code' => $customer->member_code,
                'loyalty_tier' => $customer->loyalty_tier,
                'loyalty_points' => $availablePoints,
            ] : null,
            'voucher' => $validatedVoucher ? $this->serializeVoucher($validatedVoucher) : null,
            'eligible_vouchers' => $customer
                 ? $this->eligibleVouchersForCustomer($customer, $subtotalAfterPromo, $at, $outlet)
                     ->map(fn (CustomerVoucher $eligibleVoucher) => $this->serializeVoucher($eligibleVoucher))
                     ->values()
                     ->all()
                : [],
            'settings' => $this->settingsPayload(),
        ];
    }

    public function eligibleVouchersForCustomer(
        Customer $customer,
        int $subtotalAfterPromo = 0,
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): Collection {
        $at = $at ?? now();

        return $customer->vouchers()
            ->where('is_active', true)
            ->where('is_used', false)
            ->where(function ($query) use ($outlet) {
                $query->whereNull('outlet_id');
                if ($outlet) {
                    $query->orWhere('outlet_id', $outlet->id);
                }
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', $at);
            })
            ->orderBy('expires_at')
            ->get()
            ->filter(fn (CustomerVoucher $voucher) => $subtotalAfterPromo >= (int) $voucher->minimum_order)
            ->values();
    }

    public function finalizeTransaction(
        Transaction $transaction,
        ?Customer $customer,
        array $checkoutPreview
    ): ?Customer {
        // Snapshot fiscal/comisión a centavos del preview de checkout.
        // Va aquí (y no en CheckoutService) porque finalize se llama en
        // toda venta, con o sin cliente; afina el snapshot aproximado que
        // puso el hook de creación con el tax_total entero del ticket.
        $snapshotBase = data_get($checkoutPreview, 'summary.commissionable_base');
        if ($snapshotBase !== null) {
            $updates = [
                'commissionable_base' => round((float) $snapshotBase, 2),
                'tax_total_exact' => data_get($checkoutPreview, 'summary.tax_total_exact') !== null
                    ? round((float) data_get($checkoutPreview, 'summary.tax_total_exact'), 2)
                    : $transaction->tax_total_exact,
            ];
            if (config('features.commissions', true) && $transaction->commission_rate !== null) {
                $updates['commission_amount'] = round($updates['commissionable_base'] * (float) $transaction->commission_rate / 100, 2);
            }
            $transaction->forceFill($updates)->save();
            // Reparto por defecto (100% al vendedor): mismo monto exacto.
            $splits = $transaction->commissions()->get();
            if (isset($updates['commission_amount']) && $splits->count() === 1
                && (float) $splits->first()->share_percent === 100.0) {
                $splits->first()->update(['commission_amount' => $updates['commission_amount']]);
            }
        }

        if (! $customer) {
            return null;
        }

        $settings = $this->settings();
        $customer = $customer->fresh();

        if ($customer->is_loyalty_member) {
            $customer = $this->ensureMembership($customer);
        }

        $voucherCode = (string) ($transaction->customer_voucher_code ?? '');
        $voucher = $voucherCode !== ''
            ? CustomerVoucher::query()
                ->where('customer_id', $customer->id)
                ->where('code', $voucherCode)
                ->first()
            : null;

        $redeemedPoints = (int) ($transaction->loyalty_points_redeemed ?? 0);
        if ($redeemedPoints > 0 && $customer->is_loyalty_member && $settings['enable_redeem']) {
            $customer->decrement('loyalty_points', $redeemedPoints);

            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_REDEEM,
                -$redeemedPoints,
                (int) ($transaction->loyalty_discount_total ?? 0),
                'Canje de puntos en la transacción '.$transaction->invoice
            );
        }

        if ($voucher) {
            // ponytail: atomic single-use claim — reject when another checkout already used it concurrently
            $claimed = CustomerVoucher::whereKey($voucher->id)
                ->where('is_used', false)
                ->update([
                    'is_used' => true,
                    'used_at' => now(),
                    'used_transaction_id' => $transaction->id,
                ]);

            if ($claimed !== 1) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'El cupón ya se usó en otra transacción.',
                ]);
            }

            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_VOUCHER,
                0,
                (int) ($transaction->customer_voucher_discount ?? 0),
                'Cupón '.$voucher->code.' usado'
            );
        }

        $eligibleSpendForPoints = max(
            0,
            (int) $transaction->grand_total - (int) $transaction->shipping_cost
        );
        $earnedPoints = $this->calculateEarnPoints($customer, $eligibleSpendForPoints, $settings);

        $transaction->forceFill([
            'loyalty_points_earned' => $earnedPoints,
        ])->save();

        $customer->forceFill([
            'loyalty_points' => max(0, (int) $customer->loyalty_points) + $earnedPoints,
            'loyalty_total_spent' => (int) $customer->loyalty_total_spent + (int) $transaction->grand_total,
            'loyalty_transaction_count' => (int) $customer->loyalty_transaction_count + 1,
            'last_purchase_at' => now(),
        ])->save();

        if ($earnedPoints > 0) {
            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_EARN,
                $earnedPoints,
                (int) $transaction->grand_total,
                'Puntos de la transacción '.$transaction->invoice
            );
        }

        return $this->syncTier($customer->fresh());
    }

    public function validateVoucher(
        ?Customer $customer,
        mixed $voucher,
        int $subtotalAfterPromo,
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): ?CustomerVoucher {
        $at = $at ?? now();

        if (! $customer || ! $voucher instanceof CustomerVoucher) {
            return null;
        }

        if ((int) $voucher->customer_id !== (int) $customer->id) {
            return null;
        }

        if ($voucher->outlet_id && (! $outlet || (int) $voucher->outlet_id !== (int) $outlet->id)) {
            return null;
        }

        if (! $voucher->is_active || $voucher->is_used) {
            return null;
        }

        if ($voucher->starts_at && $voucher->starts_at->gt($at)) {
            return null;
        }

        if ($voucher->expires_at && $voucher->expires_at->lt($at)) {
            return null;
        }

        if ($subtotalAfterPromo < (int) $voucher->minimum_order) {
            return null;
        }

        return $voucher;
    }

    public function calculateVoucherDiscount(CustomerVoucher $voucher, int $subtotalAfterPromo): int
    {
        $discount = match ($voucher->discount_type) {
            CustomerVoucher::TYPE_PERCENTAGE => (int) round($subtotalAfterPromo * ((float) $voucher->discount_value / 100)),
            CustomerVoucher::TYPE_FIXED_AMOUNT => (int) round((float) $voucher->discount_value),
            default => 0,
        };

        return min($subtotalAfterPromo, max(0, $discount));
    }

    public function serializeVoucher(CustomerVoucher $voucher): array
    {
        return [
            'id' => $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'discount_type' => $voucher->discount_type,
            'discount_value' => (float) $voucher->discount_value,
            'minimum_order' => (int) $voucher->minimum_order,
            'expires_at' => optional($voucher->expires_at)?->toIso8601String(),
            'starts_at' => optional($voucher->starts_at)?->toIso8601String(),
            'used_at' => optional($voucher->used_at)?->toIso8601String(),
            'status' => $voucher->currentStatusLabel(),
        ];
    }

    public function syncAllMemberTiers(): void
    {
        Customer::query()
            ->where('is_loyalty_member', true)
            ->orderBy('id')
            ->chunkById(100, function ($customers) {
                foreach ($customers as $customer) {
                    $this->syncTier($customer);
                }
            });
    }

    private function calculateEarnPoints(?Customer $customer, int $eligibleSpend, array $settings): int
    {
        if (! $customer?->is_loyalty_member || ! $settings['enable_earn']) {
            return 0;
        }

        return (int) floor($eligibleSpend / max(1, (int) $settings['earn_rate_amount']));
    }

    private function recordHistory(
        Customer $customer,
        Transaction $transaction,
        string $type,
        int $pointsDelta,
        int $amountDelta,
        string $notes
    ): void {
        LoyaltyPointHistory::create([
            'customer_id' => $customer->id,
            'transaction_id' => $transaction->id,
            'type' => $type,
            'points_delta' => $pointsDelta,
            'balance_after' => max(0, (int) $customer->loyalty_points),
            'amount_delta' => max(0, $amountDelta),
            'reference' => $transaction->invoice,
            'notes' => $notes,
        ]);
    }

    private function generateMemberCode(): string
    {
        do {
            $code = 'MEM-'.Str::upper(Str::random(8));
        } while (Customer::query()->where('member_code', $code)->exists());

        return $code;
    }
}
