<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cotizaciones: única lógica de creación/edición/conversión, compartida
 * por el dashboard (Inertia) y la API REST.
 *
 * Flujo: borrador → enviada → aceptada → (cargar al POS) → convertida.
 * `vencida` se deriva de valid_until; `convertida` solo la marca el
 * checkout cuando la venta se completa (markConverted), nunca al cargar
 * el carrito: si el cajero abandona la venta, la cotización sigue viva.
 */
class QuotationService
{
    public function __construct(
        private readonly PriceListService $priceListService,
        private readonly CashierShiftService $cashierShiftService,
        private readonly PricingService $pricingService,
        private readonly ?WhatsAppNotificationService $whatsAppNotifications = null,
    ) {}

    /**
     * @param  array<int, array{product: Product, qty: int, unit_price: int|null}>  $lines
     */
    public function create(int $userId, ?Customer $customer, array $lines, ?string $validUntil, ?string $note, int $discount, ?int $warehouseId = null): Quotation
    {
        return DB::transaction(function () use ($userId, $customer, $lines, $validUntil, $note, $discount, $warehouseId) {
            $priced = $this->priceLines($customer, $lines, $discount, $this->outletForWarehouse($warehouseId));
            $quotation = Quotation::create([
                // Folio de la serie de la sucursal que cotiza (atómico,
                // con lock). Sin sucursal: temporal único y abajo el
                // legado COT-fecha-id.
                'folio' => app(DocumentSeriesService::class)->allocate('cotizacion', $warehouseId)
                    ?? 'COT-TMP-'.Str::uuid(),
                'customer_id' => $customer?->id,
                'warehouse_id' => $warehouseId,
                'price_list_id' => $priced['price_list_id'],
                'created_by' => $userId,
                'status' => 'borrador',
                'valid_until' => $validUntil,
                'subtotal' => $priced['subtotal'],
                'tax_total' => $priced['tax_total'],
                'discount' => $discount,
                'total' => $priced['total'],
                'note' => $note,
            ]);
            if (str_starts_with($quotation->folio, 'COT-TMP-')) {
                $quotation->update([
                    'folio' => 'COT-'.now()->format('Ymd').'-'.str_pad((string) $quotation->id, 4, '0', STR_PAD_LEFT),
                ]);
            }
            $quotation->items()->createMany($priced['items']);

            // Cotización automática por WhatsApp desde la sucursal que
            // cotizó, solo si esa sucursal lo tiene activo
            // (wa_auto_quotation). No debe tumbar la creación.
            try {
                ($this->whatsAppNotifications ?? app(WhatsAppNotificationService::class))
                    ->queueQuotation($quotation->fresh(['customer', 'items']));
            } catch (\Throwable) {
                // El envío manual sigue disponible en la lista.
            }

            return $quotation->fresh();
        });
    }

    /**
     * Cotizar desde el carrito actual del POS, con los precios que el
     * cajero está viendo (lista del cliente + promociones), no
     * recalculados desde cero.
     */
    public function createFromCart(User $user, ?Customer $customer, ?string $validUntil, ?string $note, int $discount): Quotation
    {
        $carts = Cart::with(['product'])
            ->where('cashier_id', $user->id)->active()->get();
        if ($carts->isEmpty()) {
            throw ValidationException::withMessages(['cart' => 'El carrito está vacío, no se puede cotizar.']);
        }

        $warehouseId = $carts->first()->warehouse_id;
        $preview = $this->pricingService->previewCart(
            $carts,
            $customer,
            null,
            $this->outletForWarehouse($warehouseId),
        );
        $previewItems = collect($preview['items'] ?? [])->keyBy('cart_id');

        $lines = $carts->map(function (Cart $cart) use ($previewItems) {
            $qty = max(1, (int) $cart->qty);
            $lineTotal = (int) data_get($previewItems->get($cart->id), 'line_total', $cart->price);

            return [
                'product' => $cart->product,
                'qty' => $qty,
                'unit_price' => (int) round($lineTotal / $qty),
            ];
        })->all();

        return $this->create($user->id, $customer, $lines, $validUntil, $note, $discount, $warehouseId);
    }

    /**
     * Reemplaza cliente/partidas y recalcula totales. Una convertida no
     * se edita. Si estaba vencida y la nueva vigencia es futura, revive
     * como borrador.
     *
     * @param  array<int, array{product: Product, qty: int, unit_price: int|null}>  $lines
     */
    public function update(Quotation $quotation, ?Customer $customer, array $lines, ?string $validUntil, ?string $note, int $discount): Quotation
    {
        return DB::transaction(function () use ($quotation, $customer, $lines, $validUntil, $note, $discount) {
            // Lock: editar no puede intercalarse con un cobro en curso
            // que ya bloqueó la cotización para revalidarla (P0-3).
            $quotation = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            if ($quotation->status === 'convertida' || $quotation->converted_transaction_id !== null) {
                throw ValidationException::withMessages(['status' => 'Una cotización convertida ya no se puede editar.']);
            }
            $priced = $this->priceLines($customer, $lines, $discount, $this->outletForWarehouse($quotation->warehouse_id));
            $quotation->update([
                'customer_id' => $customer?->id,
                'price_list_id' => $priced['price_list_id'],
                'valid_until' => $validUntil,
                'subtotal' => $priced['subtotal'],
                'tax_total' => $priced['tax_total'],
                'discount' => $discount,
                'total' => $priced['total'],
                'note' => $note,
                'status' => $quotation->status === 'vencida'
                    && $validUntil && $validUntil >= today()->toDateString()
                    ? 'borrador'
                    : $quotation->status,
            ]);
            $quotation->items()->delete();
            $quotation->items()->createMany($priced['items']);

            return $quotation->fresh();
        });
    }

    public function updateStatus(Quotation $quotation, string $status): Quotation
    {
        if ($status === 'convertida') {
            throw ValidationException::withMessages(['status' => 'Convertida solo se marca al cobrar la venta en el POS.']);
        }
        if ($status === 'vencida') {
            throw ValidationException::withMessages(['status' => 'Vencida se calcula sola con la fecha de vigencia; ajusta la vigencia si necesitas cambiarla.']);
        }

        return DB::transaction(function () use ($quotation, $status) {
            $quotation = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $current = $quotation->effective_status;
            if ($status === $current) {
                return $quotation;
            }
            if (! in_array($status, Quotation::TRANSITIONS[$current] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => "Una cotización {$current} no puede pasar a {$status}.",
                ]);
            }
            if ($current === 'vencida' && $quotation->valid_until?->lt(today())) {
                throw ValidationException::withMessages([
                    'status' => 'La vigencia ya venció: edita la cotización y extiende la vigencia para reactivarla.',
                ]);
            }

            $quotation->update(['status' => $status]);

            return $quotation;
        });
    }

    /**
     * Convertir a venta: carga las partidas al carrito del POS con el
     * precio cotizado bloqueado (price_override). La cotización NO se
     * marca convertida aquí; eso lo hace el checkout al cobrar.
     *
     * Cargar el carrito no reserva la cotización: dos cajeros pueden
     * cargarla, pero el cobro bloquea la fila y revalida
     * (lockAndValidateForCheckout), así solo el primer cobro convierte
     * y el segundo se rechaza sin vender (P0-3).
     */
    public function convertToCart(User $user, Quotation $quotation): Quotation
    {
        $this->assertChargeable($quotation);
        $shift = $this->cashierShiftService->getActiveShiftForUser($user->id);
        if (! $shift) {
            throw ValidationException::withMessages(['status' => 'Abre tu turno de caja en el POS para convertir la cotización a venta.']);
        }

        return DB::transaction(function () use ($user, $quotation, $shift) {
            // Mismo orden de locks que el checkout (carritos ->
            // cotización) para no interbloquearse con un cobro.
            Cart::where('cashier_id', $user->id)->active()->orderBy('id')->lockForUpdate()->get();
            $quotation = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $this->assertChargeable($quotation);
            $quotation->loadMissing('items.product');
            $missing = $quotation->items->filter(fn ($item) => ! $item->product);
            if ($missing->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'status' => 'Hay productos que ya no existen en el catálogo: '
                        .$missing->pluck('description')->implode(', ')
                        .'. Edita la cotización para quitarlos.',
                ]);
            }
            $inactive = $quotation->items->filter(fn ($item) => ! $item->product->is_active);
            if ($inactive->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'status' => 'Hay productos inactivos: '
                        .$inactive->pluck('description')->implode(', ')
                        .'. Actívalos o edita la cotización.',
                ]);
            }

            Cart::where('cashier_id', $user->id)->active()->delete();
            foreach ($quotation->items as $item) {
                Cart::create([
                    'cashier_id' => $user->id,
                    'warehouse_id' => $shift->warehouse_id,
                    'product_id' => $item->product_id,
                    'unit_id' => $item->product?->baseUnit()?->id,
                    'conversion_factor' => 1,
                    'qty' => $item->qty,
                    'price' => $item->unit_price * $item->qty,
                    'quotation_id' => $quotation->id,
                    'price_override' => $item->unit_price,
                ]);
            }

            return $quotation->fresh();
        });
    }

    /**
     * Revalidación al cobrar (P0-3), dentro de la transacción del
     * checkout: bloquea la fila de la cotización y exige que el
     * carrito sea exactamente lo cotizado — mismo cliente, misma
     * sucursal, mismas partidas/productos/precios/cantidades, vigente
     * y sin convertir. Editar/borrar la cotización ya cargada, subir
     * una cantidad conservando el precio especial, agregar productos
     * ajenos o mezclar dos cotizaciones se rechaza aquí; el descuento
     * que cobra el checkout sale de la cotización bloqueada, nunca
     * del query/input del cliente.
     *
     * Devuelve la cotización bloqueada, o null si el carrito no viene
     * de una cotización.
     *
     * @param  iterable<Cart>  $carts
     */
    public function lockAndValidateForCheckout(iterable $carts, ?Customer $customer, ?int $warehouseId): ?Quotation
    {
        $carts = collect($carts)->values();

        // Precio bloqueado sin cotización (p. ej. la cotización se
        // borró y el FK dejó quotation_id en null): nunca se cobra un
        // price_override huérfano.
        if ($carts->contains(fn (Cart $cart) => $cart->price_override !== null && ! $cart->quotation_id)) {
            throw ValidationException::withMessages([
                'quotation' => 'El carrito trae un precio de cotización que ya no existe. Vacía el carrito y vuelve a cargar la cotización.',
            ]);
        }

        $ids = $carts->pluck('quotation_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return null;
        }
        if ($ids->count() > 1) {
            throw ValidationException::withMessages([
                'quotation' => 'No se pueden cobrar dos cotizaciones en una misma venta. Cobra una por una.',
            ]);
        }
        if ($carts->contains(fn (Cart $cart) => ! $cart->quotation_id)) {
            throw ValidationException::withMessages([
                'quotation' => 'La venta de una cotización no puede llevar productos ajenos a ella. Quítalos del carrito o cobra la cotización por separado.',
            ]);
        }

        $quotation = Quotation::whereKey($ids->first())->lockForUpdate()->first();
        if (! $quotation) {
            throw ValidationException::withMessages([
                'quotation' => 'La cotización del carrito ya no existe. Vacía el carrito y vuelve a cargarla.',
            ]);
        }
        $this->assertChargeable($quotation);

        if ((int) ($quotation->customer_id ?? 0) !== (int) ($customer?->id ?? 0)) {
            throw ValidationException::withMessages([
                'quotation' => "La cotización {$quotation->folio} es de otro cliente. Cobra con el cliente cotizado o vuelve a cotizar.",
            ]);
        }
        if ($quotation->warehouse_id !== null && $warehouseId !== null
            && (int) $quotation->warehouse_id !== $warehouseId) {
            throw ValidationException::withMessages([
                'quotation' => "La cotización {$quotation->folio} es de otra sucursal. Cóbala en la sucursal que la cotizó.",
            ]);
        }

        $quotation->loadMissing('items.product');
        $inactive = $quotation->items->filter(fn ($item) => ! $item->product || ! $item->product->is_active);
        if ($inactive->isNotEmpty()) {
            throw ValidationException::withMessages([
                'quotation' => 'Hay productos inactivos o que ya no existen: '
                    .$inactive->pluck('description')->implode(', ')
                    .'. Edita la cotización y vuelve a cargarla.',
            ]);
        }

        // Partidas exactas: producto + precio cotizado => cantidad.
        $expected = [];
        foreach ($quotation->items as $item) {
            $key = (int) $item->product_id.'|'.(int) $item->unit_price;
            $expected[$key] = ($expected[$key] ?? 0) + (int) $item->qty;
        }
        $actual = [];
        foreach ($carts as $cart) {
            // El precio cotizado es por unidad base: una línea con
            // conversión (caja x12) a precio de pieza no es lo cotizado.
            if (abs((float) ($cart->conversion_factor ?? 1) - 1.0) > 0.0001
                || $cart->price_override === null) {
                throw ValidationException::withMessages([
                    'quotation' => 'El carrito ya no coincide con la cotización. Vuelve a cargarla desde Cotizaciones.',
                ]);
            }
            $key = (int) $cart->product_id.'|'.(int) $cart->price_override;
            $actual[$key] = ($actual[$key] ?? 0) + (int) $cart->qty;
        }
        ksort($expected);
        ksort($actual);
        if ($expected !== $actual) {
            throw ValidationException::withMessages([
                'quotation' => "El carrito ya no coincide con la cotización {$quotation->folio} (partidas, precios o cantidades cambiaron). Vuelve a cargarla desde Cotizaciones.",
            ]);
        }

        $gross = (int) $quotation->items->sum(fn ($item) => (int) $item->unit_price * (int) $item->qty);
        if ((int) $quotation->discount < 0 || (int) $quotation->discount > $gross) {
            throw ValidationException::withMessages([
                'quotation' => "El descuento de la cotización {$quotation->folio} no es válido. Edítala y vuelve a cargarla.",
            ]);
        }

        return $quotation;
    }

    /** Estado/vigencia cobrables; `aceptada` no vence (regla actual del modelo). */
    private function assertChargeable(Quotation $quotation): void
    {
        if ($quotation->status === 'convertida' || $quotation->converted_transaction_id !== null) {
            throw ValidationException::withMessages(['status' => 'Esta cotización ya fue convertida a venta.']);
        }
        if (! in_array($quotation->status, ['borrador', 'enviada', 'aceptada'], true)) {
            throw ValidationException::withMessages([
                'status' => "Una cotización {$quotation->status} no se puede cobrar.",
            ]);
        }
        if ($quotation->isExpired()) {
            throw ValidationException::withMessages([
                'status' => "La cotización {$quotation->folio} venció el {$quotation->valid_until?->format('d/m/Y')}. Extiende la vigencia para poder cobrarla.",
            ]);
        }
    }

    /**
     * El checkout completó la venta de estas cotizaciones: ahora sí
     * quedan convertidas y ligadas a la transacción. La actualización
     * es condicional: si otra venta ya la convirtió, se lanza error y
     * la transacción del checkout se revierte completa (sin doble
     * cobro ni doble descuento de stock).
     *
     * @param  iterable<int>  $quotationIds
     */
    public function markConverted(iterable $quotationIds, Transaction $transaction): void
    {
        $ids = collect($quotationIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $updated = Quotation::whereIn('id', $ids)
            ->where('status', '!=', 'convertida')
            ->whereNull('converted_transaction_id')
            ->update([
                'status' => 'convertida',
                'converted_transaction_id' => $transaction->id,
            ]);

        if ($updated !== $ids->count()) {
            throw ValidationException::withMessages([
                'quotation' => 'Esta cotización ya fue convertida a venta.',
            ]);
        }
    }

    public function delete(Quotation $quotation): void
    {
        DB::transaction(function () use ($quotation) {
            $locked = Quotation::whereKey($quotation->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            if ($locked->status === 'convertida' || $locked->converted_transaction_id !== null) {
                throw ValidationException::withMessages(['status' => 'Una cotización convertida no se puede eliminar.']);
            }
            $locked->delete();
        });
    }

    private function outletForWarehouse(?int $warehouseId): ?Outlet
    {
        return $warehouseId
            ? Warehouse::with('outlet')->find($warehouseId)?->outlet
            : null;
    }

    /**
     * Precio de la lista del cliente en la sucursal que cotiza (editable
     * si viene unit_price). Precios con IVA incluido: el IVA se
     * desglosa, no se suma. Partidas repetidas del mismo producto y
     * precio se juntan en una sola línea.
     *
     * @param  array<int, array{product: Product, qty: int, unit_price: int|null}>  $lines
     */
    private function priceLines(?Customer $customer, array $lines, int $discount, ?Outlet $outlet = null): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un producto a la cotización.']);
        }
        if ($discount < 0) {
            throw ValidationException::withMessages(['discount' => 'El descuento no puede ser negativo.']);
        }

        $priceList = $this->priceListService->getApplicablePriceList($customer, $outlet);
        $items = [];
        foreach ($lines as $line) {
            $product = $line['product'];
            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Hay un producto que ya no existe en el catálogo.']);
            }
            if (! $product->is_active) {
                throw ValidationException::withMessages(['items' => "El producto {$product->title} está inactivo y no se puede cotizar."]);
            }
            $qty = max(1, (int) $line['qty']);
            $unitPrice = $line['unit_price'] !== null
                ? (int) $line['unit_price']
                : $this->priceListService->getBasePrice($product, $customer, $outlet);

            $key = $product->id.'|'.$unitPrice;
            if (isset($items[$key])) {
                $items[$key]['qty'] += $qty;
            } else {
                $items[$key] = [
                    'product_id' => $product->id,
                    'description' => $product->title,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'tax_rate' => (float) ($product->tax_rate ?? 16),
                ];
            }
        }

        $subtotal = 0;
        $taxTotal = 0;
        foreach ($items as &$item) {
            $item['line_total'] = $item['unit_price'] * $item['qty'];
            $taxRate = $item['tax_rate'];
            $tax = $taxRate > 0
                ? (int) round($item['line_total'] - $item['line_total'] / (1 + $taxRate / 100))
                : 0;
            $subtotal += $item['line_total'] - $tax;
            $taxTotal += $tax;
        }
        unset($item);

        $gross = $subtotal + $taxTotal;
        if ($discount > $gross) {
            throw ValidationException::withMessages([
                'discount' => 'El descuento ($'.number_format($discount).') no puede ser mayor que el total cotizado ($'.number_format($gross).').',
            ]);
        }

        return [
            'price_list_id' => $priceList?->id,
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'total' => $gross - $discount,
            'items' => array_values($items),
        ];
    }
}
