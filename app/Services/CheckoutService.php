<?php

namespace App\Services;

use App\Events\TransactionCompleted;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Quotation;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\User;
use App\Support\Checkout\CheckoutContext;
use App\Support\Checkout\CheckoutResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
        private readonly PriceListService $priceListService,
        private readonly BatchService $batchService,
        private readonly TransactionTenderService $tenderService,
        private readonly StockMutationService $stockMutationService,
        private readonly QuotationService $quotationService,
    ) {}

    public function execute(CheckoutContext $ctx): CheckoutResult
    {
        $result = DB::transaction(function () use ($ctx) {
            $customer = $ctx->orderType === 'delivery'
                ? app(CustomerIdentityService::class)->upsertDelivery($ctx->delivery, $ctx->customer)
                : $ctx->customer;
            $activeShift = $this->cashierShiftService->requireActiveShiftForUser(
                $ctx->userId,
                lockForUpdate: true,
            );

            $carts = Cart::with(['product.units'])
                ->where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($carts->isEmpty()) {
                abort(422, 'Carrito vacío.');
            }

            if(($ctx->paymentGateway??null)==='split' && !$ctx->useTenders) throw ValidationException::withMessages(['tenders'=>'Pago dividido sin métodos: captura los tenders o elige un método. No se cobró.']);
            if($carts->contains(fn($c)=>!($c->product->is_active??true))) throw ValidationException::withMessages(['cart'=>'Hay un producto inactivo en el carrito. Quítalo; no se cobró.']);
            $this->validateCartLines($carts);

            // Cotización (P0-3): lock + revalidación completa al
            // cobrar. El descuento sale de la cotización bloqueada,
            // nunca del input/query editable del POS; un descuento
            // manual distinto en el request se ignora en esta venta.
            $quotation = $this->quotationService->lockAndValidateForCheckout(
                $carts,
                $customer,
                $activeShift->warehouse_id,
            );
            $manualDiscount = $quotation
                ? (int) $quotation->discount
                : max(0, $ctx->manualDiscount);

            $pricingPreview = $this->pricingService->previewCart($carts, $customer, null, $ctx->outlet);
            $checkoutPreview = $this->loyaltyService->previewCheckout(
                $pricingPreview,
                $customer,
                [
                    'manual_discount' => $manualDiscount,
                    'shipping_cost' => ($ctx->delivery['delivery_type'] ?? null) === 'local' ? 0 : $ctx->shippingCost,
                    'redeem_points' => $ctx->requestedRedeemPoints,
                    'voucher' => $ctx->voucher,
                ],
                null,
                $ctx->outlet,
            );

            $grandTotal = (int) data_get($checkoutPreview, 'summary.grand_total', 0);
            $appliedManualDiscount = (int) data_get($checkoutPreview, 'summary.manual_discount_total', 0);
            $loyaltyDiscount = (int) data_get($checkoutPreview, 'summary.loyalty_discount_total', 0);
            $voucherDiscount = (int) data_get($checkoutPreview, 'summary.voucher_discount_total', 0);
            $subtotalAfterPromo = (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0);

            // Motivo del descuento: el capturado en el POS; en venta de
            // cotización, la nota de la cotización o su folio (el
            // descuento ya viene documentado/autorizado ahí).
            $discountReason = trim((string) $ctx->discountReason) ?: null;
            if ($discountReason === null && $quotation && $manualDiscount > 0) {
                $discountReason = trim((string) $quotation->note)
                    ?: 'Descuento de cotización '.$quotation->folio;
            }

            // Tope de descuento manual ANTES de cobrar (P0-7): o está
            // dentro del tope, o lo autoriza quien puede aprobar
            // descuentos; ya no se cobra primero y se aprueba después.
            // Además: motivo obligatorio y nunca total $0 ni descuento
            // mayor al subtotal, ni siquiera con autorización.
            $discountApproverId = $this->assertManualDiscountAllowed(
                requestedDiscount: $manualDiscount,
                appliedDiscount: $appliedManualDiscount,
                subtotalAfterPromo: $subtotalAfterPromo,
                merchandiseBeforeManual: max(0, $subtotalAfterPromo - $voucherDiscount - $loyaltyDiscount),
                discountReason: $discountReason,
                userId: $ctx->userId,
                quotation: $quotation,
            );

            if ($ctx->isPayLater) {
                if (! $customer || ! $customer->allowsCredit()) {
                    throw ValidationException::withMessages([
                        'customer_id' => 'El crédito solo se permite a clientes registrados. Venta a Público y clientes eventuales deben pagar al momento.',
                    ]);
                }
                if ($customer->credit_limit === null || (int) $customer->credit_limit <= 0) {
                    throw ValidationException::withMessages([
                        'customer_id' => 'El cliente no tiene límite de crédito capturado en su ficha. Sin límite no hay crédito.',
                    ]);
                }
                if ($customer->outstandingCredit() + $grandTotal > (int) $customer->credit_limit) {
                    throw ValidationException::withMessages([
                        'customer_id' => 'El cliente supera su límite de crédito de $'.number_format((int) $customer->credit_limit).'. Saldo actual: $'.number_format($customer->outstandingCredit()).'.',
                    ]);
                }
            }

            if ($ctx->isCashPayment && $ctx->cashAmount < $grandTotal) {
                throw ValidationException::withMessages([
                    'cash' => 'El efectivo es menor que el total de la compra.',
                ]);
            }

            if(!$ctx->useTenders && !$ctx->isPayLater) app(PaymentMethodPolicy::class)->assertAvailable($ctx->outlet,$ctx->paymentGateway ?: 'cash','collect',$ctx->bankAccountId);
            $tenders = $ctx->useTenders
                ? $this->tenderService->normalize($ctx->tenderInput, $grandTotal, allowEmpty: false, outlet: $ctx->outlet)
                : [];

            $tenderCash = (int) collect($tenders)->where('method', TransactionTender::METHOD_CASH)->sum('cash_received');
            $tenderChange = (int) collect($tenders)->sum('change');
            $paymentMethod = $ctx->useTenders
                ? (count($tenders) > 1 ? 'split' : $tenders[0]['method'])
                : ($ctx->isPayLater ? 'pay_later' : ($ctx->paymentGateway ?: 'cash'));
            $paymentStatus = $ctx->useTenders
                ? $this->tenderService->aggregateStatus($tenders)
                : ($ctx->isPayLater ? 'unpaid' : 'paid');
            $tenderBankAccountId = $ctx->useTenders
                ? (collect($tenders)->firstWhere('bank_account_id', '!==', null)['bank_account_id'] ?? null)
                : ($ctx->paymentGateway === 'bank_transfer' ? $ctx->bankAccountId : null);

            $transaction = Transaction::create([
                'cashier_id' => $ctx->userId,
                'salesperson_id' => $ctx->salespersonId,
                'cashier_shift_id' => $activeShift->id,
                'warehouse_id' => $activeShift->warehouse_id,
                'cash_register_id' => $activeShift->cash_register_id,
                'customer_id' => $customer?->id,
                // Folio de la serie de ticket de venta de la caja del
                // turno (sin caja, la de la sucursal; atómico, con lock,
                // dentro de esta misma transacción). Sin sucursal:
                // folio aleatorio legado.
                'invoice' => app(DocumentSeriesService::class)->allocate('venta', $activeShift->warehouse_id, $activeShift->cash_register_id)
                    ?? 'TRX-'.strtoupper(Str::random(10)),
                'cash' => $ctx->useTenders ? $tenderCash : $ctx->cashAmount,
                'change' => $ctx->useTenders ? $tenderChange : max(0, $ctx->cashAmount - $grandTotal),
                'discount' => $appliedManualDiscount,
                'discount_reason' => $appliedManualDiscount > 0 ? $discountReason : null,
                'discount_approval_status' => $discountApproverId ? 'approved' : null,
                'discount_approved_by' => $discountApproverId,
                'discount_approved_at' => $discountApproverId ? now() : null,
                'loyalty_points_redeemed' => (int) data_get($checkoutPreview, 'summary.applied_redeem_points', 0),
                'loyalty_discount_total' => $loyaltyDiscount,
                'customer_voucher_discount' => $voucherDiscount,
                'customer_voucher_code' => data_get($checkoutPreview, 'voucher.code'),
                'customer_voucher_name' => data_get($checkoutPreview, 'voucher.name'),
                'shipping_cost' => ($ctx->delivery['delivery_type'] ?? null) === 'local' ? 0 : $ctx->shippingCost,
                'courier' => $ctx->courier,
                'delivery_type' => $ctx->delivery['delivery_type'] ?? null,
                'recipient_name' => $ctx->delivery['recipient_name'] ?? null,
                'recipient_phone' => $ctx->delivery['recipient_phone'] ?? null,
                'delivery_street' => $ctx->delivery['delivery_street'] ?? null,
                'delivery_colonia' => $ctx->delivery['delivery_colonia'] ?? null,
                'delivery_municipio' => $ctx->delivery['delivery_municipio'] ?? null,
                'delivery_estado' => $ctx->delivery['delivery_estado'] ?? null,
                'delivery_cp' => $ctx->delivery['delivery_cp'] ?? null,
                'tracking_number' => $ctx->delivery['tracking_number'] ?? null,
                'delivery_shipping_cost' => $ctx->orderType === 'delivery' ? $ctx->shippingCost : 0,
                'shipping_included_in_total' => $ctx->orderType === 'delivery' && ($ctx->delivery['delivery_type'] ?? null) === 'parcel',
                'grand_total' => $grandTotal,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentStatus,
                'bank_account_id' => $tenderBankAccountId,
                'payment_reference' => $ctx->useTenders ? (collect($tenders)->pluck('payment_reference')->filter()->first()) : $ctx->paymentReference,
                'order_type' => $ctx->orderType,
                'note' => $ctx->note,
                'tax_rate' => data_get($checkoutPreview, 'summary.tax_rate'),
                'tax_total' => data_get($checkoutPreview, 'summary.tax_total', 0),
                'customer_npwp' => $ctx->customerNpwp,
                'price_list_id' => $this->priceListService->getApplicablePriceList($customer, $ctx->outlet)?->id,
                'client_uuid' => $ctx->clientUuid,
                'sync_fingerprint' => $ctx->syncFingerprint,
            ]);

            if ($ctx->useTenders) { $transaction->tenders()->createMany($tenders); }
            if (!$ctx->isPayLater && $paymentStatus==='paid') {
                $ledgerRows = $ctx->useTenders ? $tenders : [['method'=>$paymentMethod,'amount'=>$grandTotal,'bank_account_id'=>$tenderBankAccountId,'payment_reference'=>$ctx->paymentReference]];
                foreach ($ledgerRows as $i=>$row) {
                    $account = match($row['method']) { 'cash'=>'cash', 'card'=>'terminal', 'mercado_pago'=>'mercado_pago', default=>'bank' };
                    app(MoneyLedgerService::class)->record(['idempotency_key'=>'sale:'.$transaction->id.':'.($i+1),'account_type'=>$account,'account_id'=>$row['bank_account_id'] ?? null,'warehouse_id'=>$activeShift->warehouse_id,'document_type'=>'sale','document_id'=>$transaction->id,'amount_cents'=>(int)round($row['amount']*100),'method'=>$row['method'],'reference'=>$row['payment_reference'] ?? null,'created_by'=>$ctx->userId]);
                }
            }

            $this->processCartItems($transaction, $carts, $pricingPreview, $ctx->outlet, $subtotalAfterPromo, $appliedManualDiscount, $activeShift->warehouse_id, $ctx->userId);

            // Venta completada desde una cotización: ahora sí queda
            // convertida y ligada a esta transacción.
            $this->quotationService->markConverted($carts->pluck('quotation_id'), $transaction);

            Cart::where('cashier_id', $ctx->userId)
                ->active()
                ->when($ctx->onlyCartIds, fn ($q, $ids) => $q->whereIn('id', $ids))
                ->delete();

            $this->loyaltyService->finalizeTransaction($transaction, $customer, $checkoutPreview);

            if ($ctx->isPayLater) {
                Receivable::create([
                    'customer_id' => $customer?->id,
                    'transaction_id' => $transaction->id,
                    'warehouse_id' => $activeShift->warehouse_id,
                    'invoice' => $transaction->invoice,
                    'total' => $grandTotal,
                    'paid' => 0,
                    'due_date' => $ctx->dueDate,
                    'status' => 'unpaid',
                ]);
            }

            // El descuento ya pasó el tope/aprobación previa arriba:
            // nunca queda pendiente de aprobación después de cobrar.
            $needsDiscountApproval = false;

            return new CheckoutResult(
                transaction: $transaction->fresh(['customer']),
                pricingPreview: $pricingPreview,
                checkoutPreview: $checkoutPreview,
                needsDiscountApproval: $needsDiscountApproval,
                appliedManualDiscount: $appliedManualDiscount,
                tenders: $tenders,
                paymentMethod: $paymentMethod,
                paymentStatus: $paymentStatus,
                tenderBankAccountId: $tenderBankAccountId,
            );
        });

        TransactionCompleted::dispatch($result->transaction, $ctx->userId);

        return $result;
    }

    private function processCartItems(
        Transaction $transaction,
        $carts,
        array $pricingPreview,
        $outlet,
        int $subtotalAfterPromo,
        int $appliedManualDiscount,
        ?int $warehouseId,
        int $userId,
    ): void {
        $pricingItems = collect($pricingPreview['items']);

        foreach ($carts as $cart) {
            $pricingItem = $pricingItems->firstWhere('cart_id', $cart->id);
            $lineTotal = (int) data_get($pricingItem, 'line_total', $cart->price);
            $linePromoDiscount = (int) data_get($pricingItem, 'line_discount_total', 0);
            $baseUnitPrice = (int) data_get($pricingItem, 'base_unit_price', $cart->product->sell_price);
            $unitPrice = (int) data_get($pricingItem, 'effective_unit_price', $cart->product->sell_price);

            $detail = $transaction->details()->create([
                'transaction_id' => $transaction->id,
                'product_id' => $cart->product_id,
                'unit_id' => $cart->unit_id,
                'conversion_factor' => $cart->conversion_factor,
                'qty' => (int) $cart->qty,
                'note' => $cart->note,
                'base_unit_price' => $baseUnitPrice,
                'unit_price' => $unitPrice,
                'price' => $lineTotal,
                'discount_total' => $linePromoDiscount,
                'pricing_rule_id' => data_get($pricingItem, 'pricing_rule.id'),
                'pricing_rule_name' => data_get($pricingItem, 'pricing_rule.name'),
                'pricing_rule_kind' => data_get($pricingItem, 'pricing_rule.kind'),
                'pricing_group_key' => data_get($pricingItem, 'pricing_group_key'),
                'pricing_group_label' => data_get($pricingItem, 'pricing_group_label'),
            ]);

            $product = Product::find($cart->product_id);

            // HPP follows base-unit cost: cart qty is in the selling unit, buy_price is per base unit.
            if ($product->is_composite) {
                $totalBuyPrice = $product->components->sum(
                    fn ($component) => $component->buy_price * (float) $component->pivot->qty
                ) * $cart->qty * (float) ($cart->conversion_factor ?? 1);
            } else {
                $totalBuyPrice = $product->buy_price * $cart->qty * (float) ($cart->conversion_factor ?? 1);
            }

            $lineShare = $subtotalAfterPromo > 0 ? $lineTotal / $subtotalAfterPromo : 0;
            $allocatedManualDiscount = (int) round($appliedManualDiscount * $lineShare);
            $netSellPrice = max(0, $lineTotal - $allocatedManualDiscount);
            $profits = $netSellPrice - $totalBuyPrice;

            $transaction->profits()->create([
                'transaction_id' => $transaction->id,
                'total' => $profits,
            ]);

            if ($product->is_composite) {
                $product->load('components');
                foreach ($product->components as $component) {
                    $componentQty = (int) round((float) $component->pivot->qty * $cart->qty * (float) ($cart->conversion_factor ?? 1));
                    $pw = $warehouseId
                        ? ProductWarehouse::where([
                            'product_id' => $component->id,
                            'warehouse_id' => $warehouseId,
                        ])->lockForUpdate()->first()
                        : null;
                    $available = $this->availableStock($pw, $warehouseId, (int) $component->stock);
                    if ($available < $componentQty) {
                        throw ValidationException::withMessages([
                            'stock' => "Existencia del componente {$component->title} es insuficiente. Disponible: {$available}.",
                        ]);
                    }
                    $stockBefore = $available;
                    if ($pw) {
                        $pw->decrement('stock', $componentQty);
                    }
                    $component->decrement('stock', $componentQty);

                    $this->stockMutationService->recordMutation(
                        product: $component,
                        warehouseId: $warehouseId,
                        referenceType: 'transaction',
                        referenceId: $transaction->id,
                        mutationType: 'out',
                        qty: $componentQty,
                        stockBefore: $stockBefore,
                        stockAfter: $stockBefore - $componentQty,
                        notes: "Venta {$transaction->invoice} (componente compuesto {$product->title})",
                        userId: $userId,
                    );
                }
            } elseif ($product->tracksStock()) {
                $baseQty = (int) round($cart->qty * (float) ($cart->conversion_factor ?? 1));

                $pw = $warehouseId
                    ? ProductWarehouse::where([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                    ])->lockForUpdate()->first()
                    : null;
                $available = $this->availableStock($pw, $warehouseId, (int) $product->stock);
                if ($available < $baseQty) {
                    throw ValidationException::withMessages([
                        'stock' => "Existencia {$product->title} es insuficiente. Disponible: {$available}.",
                    ]);
                }
                $stockBefore = $available;
                if ($pw) {
                    $pw->decrement('stock', $baseQty);
                }
                $product->decrement('stock', $baseQty);

                $this->stockMutationService->recordMutation(
                    product: $product,
                    warehouseId: $warehouseId,
                    referenceType: 'transaction',
                    referenceId: $transaction->id,
                    mutationType: 'out',
                    qty: $baseQty,
                    stockBefore: $stockBefore,
                    stockAfter: $stockBefore - $baseQty,
                    notes: "Venta {$transaction->invoice}",
                    userId: $userId,
                );

                if ($warehouseId) {
                    $batches = ProductBatch::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouseId)
                        ->where('stock', '>', 0)->sellable()
                        ->where(function (Builder $q) {
                            $q->whereNull('expired_at')->orWhereDate('expired_at', '>=', now()->toDateString());
                        })
                        ->fefo()
                        ->lockForUpdate()
                        ->get();

                    $hasAnyBatch = ProductBatch::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouseId)
                        ->where('stock', '>', 0)
                        ->exists();
                    if ($hasAnyBatch && $batches->isEmpty()) {
                        throw ValidationException::withMessages([
                            'stock' => "El lote de {$product->title} está vencido y no se puede vender.",
                        ]);
                    }
                    if ($batches->isNotEmpty()) {
                        $covered = (int) $batches->sum('stock');
                        if ($covered < $baseQty) {
                            throw ValidationException::withMessages([
                                'stock' => "Existencia del lote {$product->title} es insuficiente. Disponible: {$covered}.",
                            ]);
                        }
                        $remaining = $baseQty;
                        $firstBatchId = null;
                        foreach ($batches as $batch) {
                            if ($remaining <= 0) {
                                break;
                            }
                            $take = min((int) $batch->stock, $remaining);
                            $batch->decrement('stock', $take);
                            $remaining -= $take;
                            $firstBatchId ??= $batch->id;
                            $detail->batchAllocations()->create([
                                'product_batch_id' => $batch->id,
                                'qty' => $take,
                            ]);
                        }
                        $detail->update(['product_batch_id' => $firstBatchId]);
                    }
                }
            }
        }
    }

    /**
     * Stock vendible en la sucursal del turno (P0-4): sin fila
     * product_warehouse en esa sucursal el disponible es 0, nunca el
     * agregado global (que incluye stock de la otra sucursal). Solo
     * un turno legado sin almacén usa el global, porque no hay
     * sucursal contra la cual validar.
     */
    private function availableStock(?ProductWarehouse $pivot, ?int $warehouseId, int $globalStock): int
    {
        return $warehouseId ? (int) ($pivot?->stock ?? 0) : $globalStock;
    }

    /**
     * Cantidades cobrables según el modelo (P0-8): carts.qty,
     * transaction_details.qty y el stock son enteros, así que una
     * cantidad fraccionaria (0.5, 1.9) o una conversión que no da
     * piezas enteras se rechaza antes de cobrar en vez de cobrar
     * $0/1 y descontar 2. La unidad y su conversión deben ser las
     * configuradas para el producto (no editables en el carrito).
     */
    private function validateCartLines($carts): void
    {
        foreach ($carts as $cart) {
            $product = $cart->product;
            if (! $product) {
                throw ValidationException::withMessages([
                    'cart' => 'Hay un producto que ya no existe en el catálogo. Quítalo del carrito.',
                ]);
            }

            $qty = (float) $cart->qty;
            if ($qty <= 0 || abs($qty - round($qty)) > 0.000001) {
                throw ValidationException::withMessages([
                    'qty' => "La cantidad de {$product->title} debe ser un número entero mayor a cero.",
                ]);
            }

            $factor = (float) ($cart->conversion_factor ?? 1);
            if ($factor <= 0) {
                throw ValidationException::withMessages([
                    'qty' => "La unidad de venta de {$product->title} no es válida. Quítalo del carrito y vuelve a agregarlo.",
                ]);
            }

            if ($cart->unit_id) {
                $unit = $product->relationLoaded('units')
                    ? $product->units->firstWhere('id', (int) $cart->unit_id)
                    : $product->units()->whereKey($cart->unit_id)->first();
                if (! $unit || abs((float) $unit->pivot->conversion_factor - $factor) > 0.0001) {
                    throw ValidationException::withMessages([
                        'qty' => "La unidad de venta de {$product->title} no coincide con la configurada. Quítalo del carrito y vuelve a agregarlo.",
                    ]);
                }
            }

            if ($product->is_composite) {
                $product->loadMissing('components');
                foreach ($product->components as $component) {
                    $needed = (float) $component->pivot->qty * $qty * $factor;
                    if (abs($needed - round($needed)) > 0.000001) {
                        throw ValidationException::withMessages([
                            'qty' => "La cantidad de {$product->title} no da piezas enteras de sus componentes.",
                        ]);
                    }
                }
            } elseif (abs($qty * $factor - round($qty * $factor)) > 0.000001) {
                throw ValidationException::withMessages([
                    'qty' => "La cantidad de {$product->title} en esa unidad no da piezas enteras. Vende piezas completas o la unidad completa.",
                ]);
            }
        }
    }

    /**
     * Tope seguro de descuento manual, antes de cobrar (P0-7).
     *
     * Reglas duras (nadie las salta, ni gerente/super-admin):
     * - Motivo obligatorio si el descuento es > 0 (mín. 3 caracteres);
     *   queda guardado en transactions.discount_reason.
     * - El descuento pedido no puede exceder el subtotal (después de
     *   promociones): antes se recortaba en silencio al aplicar.
     * - No puede llevar la mercancía a $0: si el descuento alcanza lo
     *   que queda por pagar de mercancía (subtotal − cupón − puntos),
     *   se rechaza aunque el total incluyera envío. Una venta en $0
     *   no es un descuento, es otra operación.
     *
     * Tope sin autorización:
     * - Config existente: discount_approval_threshold (monto) y
     *   discount_approval_percent_threshold (% del subtotal después
     *   de promociones) son el máximo sin aprobación previa; si
     *   están configurados, mandan ellos.
     * - Default conservador documentado: sin configuración (ambos
     *   en 0, como nace el sistema) el máximo sin aprobación es
     *   10% del subtotal. Antes era ilimitado hasta 100%.
     * - Quien tiene el permiso discounts-approve (gerente/super-admin
     *   en los roles sembrados) puede autorizar arriba del tope al
     *   cobrar; en una cotización también cuenta como aprobación
     *   previa que quien la creó tenga ese permiso.
     *
     * Devuelve el id de quien autorizó si el descuento rebasó el
     * tope pero quedó aprobado (se registra en la transacción), o
     * null si estaba dentro del tope.
     */
    private function assertManualDiscountAllowed(
        int $requestedDiscount,
        int $appliedDiscount,
        int $subtotalAfterPromo,
        int $merchandiseBeforeManual,
        ?string $discountReason,
        int $userId,
        ?Quotation $quotation,
    ): ?int {
        if ($requestedDiscount <= 0) {
            return null;
        }

        if ($discountReason === null || mb_strlen($discountReason) < 3) {
            throw ValidationException::withMessages([
                'discount_reason' => 'Captura el motivo del descuento manual para poder cobrar.',
            ]);
        }

        if ($requestedDiscount > $subtotalAfterPromo) {
            throw ValidationException::withMessages([
                'discount' => 'El descuento de $'.number_format($requestedDiscount)
                    .' excede el subtotal de $'.number_format($subtotalAfterPromo)
                    .'. Reduce el descuento.',
            ]);
        }

        if ($merchandiseBeforeManual <= 0 || $requestedDiscount >= $merchandiseBeforeManual) {
            throw ValidationException::withMessages([
                'discount' => 'El descuento no puede llevar el total a $0. '
                    .'Debe quedar al menos $1 por cobrar de mercancía.',
            ]);
        }

        $amountCap = Setting::getInt('discount_approval_threshold', 0);
        $percentCap = Setting::getInt('discount_approval_percent_threshold', 0);
        if ($amountCap <= 0 && $percentCap <= 0) {
            $percentCap = 10;
        }

        $percent = $subtotalAfterPromo > 0
            ? $appliedDiscount / $subtotalAfterPromo * 100
            : 100.0;
        $overAmount = $amountCap > 0 && $appliedDiscount > $amountCap;
        $overPercent = $percentCap > 0 && $percent > $percentCap + 0.000001;

        if (! $overAmount && ! $overPercent) {
            return null;
        }

        if ($this->canApproveDiscount($userId)) {
            return $userId;
        }
        if ($quotation?->created_by && $this->canApproveDiscount((int) $quotation->created_by)) {
            return (int) $quotation->created_by;
        }

        $caps = [];
        if ($amountCap > 0) {
            $caps[] = 'máximo $'.number_format($amountCap);
        }
        if ($percentCap > 0) {
            $caps[] = 'máximo '.$percentCap.'% del subtotal';
        }

        throw ValidationException::withMessages([
            'discount' => 'El descuento de $'.number_format($appliedDiscount)
                .' supera el tope sin aprobación previa ('.implode(', ', $caps).'). '
                .'Reduce el descuento o pide a un gerente que autorice/cobre la venta.',
        ]);
    }

    private function canApproveDiscount(int $userId): bool
    {
        $user = User::find($userId);

        return $user !== null
            && ($user->can('discounts-approve') || $user->hasRole(['super-admin', 'manager']));
    }
}
