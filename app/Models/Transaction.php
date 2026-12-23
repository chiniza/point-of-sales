<?php

namespace App\Models;

use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Concerns\HasDateRangeScope;
use App\Models\Concerns\HasWarehouseScope;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Transaction extends Model
{
    use HasDateRangeScope;
    use HasFactory;
    use HasWarehouseScope;

    protected static function booted(): void
    {
        static::created(function ($transaction) {
            if (config('features.commissions', true) && $transaction->salesperson_id && $transaction->commissions()->doesntExist()) {
                $transaction->commissions()->create([
                    'user_id' => $transaction->salesperson_id,
                    'share_percent' => 100,
                    'commission_rate' => $transaction->commission_rate ?? 2.5,
                    'commission_amount' => $transaction->commission_amount ?? 0,
                ]);
            }

            // Ticket automático por WhatsApp desde la sucursal de la venta,
            // solo si esa sucursal lo tiene activo (wa_auto_invoice). Nunca
            // debe tumbar la venta: cualquier fallo se ignora aquí y el
            // envío manual sigue disponible en el historial.
            $status = $transaction->payment_status;
            $statusValue = $status instanceof PaymentStatus ? $status->value : $status;
            if (in_array($statusValue, [PaymentStatus::Paid->value, PaymentStatus::Unpaid->value], true)
                && ($transaction->customer_id || $transaction->recipient_phone)) {
                try {
                    app(WhatsAppNotificationService::class)->queueTicket($transaction);
                } catch (\Throwable) {
                    // WhatsApp no debe bloquear el cobro.
                }
            }
        });

        static::updating(function ($transaction) {
            // paid_at = fecha de cobro completo. Este hook cubre checkout
            // (creación), confirmación de transferencia, webhooks y cobro
            // de crédito (PayReceivableAction actualiza payment_status),
            // sin tocar cada flujo. Si el cobro viene de una cuenta por
            // cobrar, manda la fecha del último pago aplicado registrado,
            // no la fecha en que se capturó/aprobó.
            if (! $transaction->isDirty('payment_status') || $transaction->isDirty('paid_at')) {
                return;
            }
            $new = $transaction->payment_status instanceof PaymentStatus
                ? $transaction->payment_status->value
                : $transaction->payment_status;
            $old = $transaction->getOriginal('payment_status');
            $old = $old instanceof PaymentStatus ? $old->value : $old;
            if ($new === PaymentStatus::Paid->value && $old !== PaymentStatus::Paid->value) {
                $transaction->paid_at = $transaction->receivablePaymentDate() ?? now();
            } elseif ($new !== PaymentStatus::Paid->value && $old === PaymentStatus::Paid->value) {
                // Dejó de estar pagada (ej. pago rechazado): sin fecha de
                // cobro hasta que se pague completa otra vez.
                $transaction->paid_at = null;
            }
        });

        static::creating(function ($transaction) {
            // Comisión de vendedor: por defecto el cajero en sesión; se guarda
            // snapshot del % para que cambios futuros no alteren ventas pasadas.
            $transaction->salesperson_id ??= $transaction->cashier_id;
            $status = $transaction->payment_status instanceof PaymentStatus
                ? $transaction->payment_status->value
                : $transaction->payment_status;
            if ($status === PaymentStatus::Paid->value && empty($transaction->paid_at)) {
                $transaction->paid_at = $transaction->created_at ?? now();
            }
            // Snapshot de base con la semántica nueva de tax_total (IVA ya
            // con descuento e incluye el IVA del envío paquetería). El
            // checkout lo afina a centavos en LoyaltyService::finalizeTransaction.
            if ($transaction->commissionable_base === null) {
                $transaction->commissionable_base = $transaction->deriveCommissionableBase();
            }
            if (! config('features.commissions', true)) {
                // Módulo apagado: sin snapshot ni reparto; datos dormidos.
                $transaction->commission_rate = null;
                $transaction->commission_amount = null;
                $transaction->commission_is_shared = false;
            } else {
                // % por lista aplicada (ej. Mayoreo menor); en blanco, el del vendedor.
                if ($transaction->commission_rate === null && $transaction->price_list_id) {
                    $transaction->commission_rate = PriceList::whereKey($transaction->price_list_id)->value('commission_rate');
                }
                if ($transaction->commission_rate === null && $transaction->salesperson_id) {
                    $transaction->commission_rate = User::whereKey($transaction->salesperson_id)->value('commission_rate') ?? 0;
                }
                if ($transaction->commission_amount === null) {
                    $transaction->commission_amount = round($transaction->commissionableBase() * ($transaction->commission_rate ?? 0) / 100, 2);
                }
            }
            $transaction->access_token = (string) Str::uuid();
        });
    }

    protected $fillable = [
        'cashier_id',
        'salesperson_id',
        'cashier_shift_id',
        'warehouse_id',
        'cash_register_id',
        'customer_id',
        'invoice',
        'client_uuid',
        'sync_fingerprint',
        'cash',
        'change',
        'discount',
        'discount_reason',
        'loyalty_points_earned',
        'loyalty_points_redeemed',
        'loyalty_discount_total',
        'customer_voucher_discount',
        'customer_voucher_code',
        'customer_voucher_name',
        'shipping_cost',
        'delivery_type', 'recipient_name', 'recipient_phone', 'delivery_street',
        'delivery_colonia', 'delivery_municipio', 'delivery_estado', 'delivery_cp',
        'tracking_number', 'delivery_shipping_cost', 'shipping_included_in_total',
        'courier',
        'grand_total',
        'commission_rate',
        'commission_amount',
        'commission_is_shared',
        'commissionable_base',
        'tax_total_exact',
        'paid_at',
        'payment_method',
        'payment_status',
        'payment_reference',
        'payment_url',
        'qr_string',
        'order_type',
        'note',
        'bank_account_id',
        'tax_rate',
        'tax_total',
        'customer_npwp',
        'price_list_id',
        'discount_approved_by',
        'discount_approved_at',
        'discount_approval_status',
        'access_token',
    ];

    protected $casts = [
        'cashier_id' => 'integer',
        'cashier_shift_id' => 'integer',
        'customer_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'cash' => 'integer',
        'change' => 'integer',
        'discount' => 'integer',
        'loyalty_points_earned' => 'integer',
        'loyalty_points_redeemed' => 'integer',
        'loyalty_discount_total' => 'integer',
        'customer_voucher_discount' => 'integer',
        'shipping_cost' => 'integer',
        'delivery_shipping_cost' => 'integer',
        'shipping_included_in_total' => 'boolean',
        'grand_total' => 'integer',
        'commission_rate' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'commission_is_shared' => 'boolean',
        'commissionable_base' => 'decimal:2',
        'tax_total_exact' => 'decimal:2',
        'paid_at' => 'datetime',
        'bank_account_id' => 'integer',
        'tax_rate' => 'decimal:2',
        'tax_total' => 'integer',
        'discount_approved_at' => 'datetime',
        'payment_status' => PaymentStatus::class,
        'order_type' => OrderType::class,
    ];

    /**
     * Envío que sí sumó al total cobrado (paquetería). El local se registra
     * en delivery_shipping_cost pero no suma y shipping_cost queda en 0;
     * si alguien captura shipping_cost en una venta local, no se resta.
     */
    public function includedShippingCost(): float
    {
        if ($this->shipping_included_in_total) {
            return (float) max($this->shipping_cost ?? 0, $this->delivery_shipping_cost ?? 0);
        }
        if (($this->delivery_type ?? null) === 'local') {
            return 0.0;
        }

        return (float) ($this->shipping_cost ?? 0);
    }

    /**
     * Base comisionable: mercancía sin IVA (precios con IVA incluido;
     * 0% = precio completo), sin envío y ya con descuentos.
     *
     * Con snapshot (ventas nuevas) manda el snapshot. Sin snapshot es una
     * venta legacy cuyo tax_total era pre-descuento e incluía el IVA del
     * envío a la tasa efectiva del ticket: se prorratea el IVA de
     * mercancía por el descuento y el IVA del envío no se resta dos veces.
     * Ej. $1,160 − $116 descuento, tax_total legacy $160 → base $900.
     */
    public function commissionableBase(): float
    {
        if ($this->commissionable_base !== null) {
            return max(0, (float) $this->commissionable_base);
        }

        $shipping = $this->includedShippingCost();
        $merchGross = max(0, (float) ($this->grand_total ?? 0) - $shipping);
        $rate = (float) ($this->tax_rate ?? 0);
        $shippingTax = $rate > 0 ? $shipping - $shipping / (1 + $rate / 100) : 0.0;
        $merchTaxPreDiscount = max(0, (float) ($this->tax_total ?? 0) - $shippingTax);
        $discounts = (float) ($this->discount ?? 0)
            + (float) ($this->loyalty_discount_total ?? 0)
            + (float) ($this->customer_voucher_discount ?? 0);
        $merchTax = $discounts > 0 && $merchGross + $discounts > 0
            ? $merchTaxPreDiscount * $merchGross / ($merchGross + $discounts)
            : $merchTaxPreDiscount;

        return round(max(0, $merchGross - $merchTax), 2);
    }

    /**
     * Base derivada con la semántica nueva: tax_total ya viene con el
     * descuento aplicado e incluye el IVA del envío paquetería (16%, es un
     * servicio aunque la mercancía sea 0%). Restar grand − tax − envío
     * restaría el IVA del envío dos veces; se suma de vuelta.
     * Ej. mercancía $1,160 − $116 + envío $116: grand $1,160,
     * tax_total $144 + $16 = $160 → base $900.
     */
    public function deriveCommissionableBase(): float
    {
        $shipping = $this->includedShippingCost();
        $shippingTax = $shipping - $shipping / 1.16;
        $tax = $this->tax_total_exact !== null
            ? (float) $this->tax_total_exact
            : (float) ($this->tax_total ?? 0);

        return round(max(0, (float) ($this->grand_total ?? 0) - $shipping - ($tax - $shippingTax)), 2);
    }

    /** Fecha que atribuye comisión/meta: cobro completo, fallback creación. */
    public function commissionDate(): ?CarbonInterface
    {
        return $this->paid_at ?? $this->created_at;
    }

    /** Último pago aplicado de la cuenta por cobrar, si existe. */
    public function receivablePaymentDate(): ?CarbonInterface
    {
        if (! $this->exists) {
            return null;
        }
        $date = ReceivablePayment::query()
            ->join('receivables', 'receivables.id', '=', 'receivable_payments.receivable_id')
            ->where('receivables.transaction_id', $this->id)
            ->where('receivable_payments.approval_status', 'approved')
            ->max('receivable_payments.paid_at');

        return $date ? Carbon::parse($date) : null;
    }

    public function cfdiInvoice()
    {
        return $this->hasOne(CfdiInvoice::class);
    }

    public function cfdiGlobalInvoices()
    {
        return $this->belongsToMany(CfdiInvoice::class, 'cfdi_global_tickets');
    }

    public function details()
    {
        return $this->hasMany(TransactionDetail::class);
    }

    /**
     * customer
     *
     * @return void
     */
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * cashier
     *
     * @return void
     */
    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function commissions()
    {
        return $this->hasMany(TransactionCommission::class);
    }

    public function priceList()
    {
        return $this->belongsTo(PriceList::class);
    }

    public function salesperson()
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    public function cashierShift()
    {
        return $this->belongsTo(CashierShift::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function cashRegister()
    {
        return $this->belongsTo(CashRegister::class);
    }

    /**
     * bankAccount
     *
     * @return void
     */
    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * profits
     *
     * @return void
     */
    public function profits()
    {
        return $this->hasMany(Profit::class);
    }

    public function receivable()
    {
        return $this->hasOne(Receivable::class);
    }

    public function salesReturns()
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function tenders()
    {
        return $this->hasMany(TransactionTender::class);
    }

    public function usedCustomerVoucher()
    {
        return $this->hasOne(CustomerVoucher::class, 'used_transaction_id');
    }

    public function campaignLogs()
    {
        return $this->hasMany(CustomerCampaignLog::class);
    }

    public function discountApprover()
    {
        return $this->belongsTo(User::class, 'discount_approved_by');
    }

    public function discountApprovalLogs()
    {
        return $this->hasMany(DiscountApprovalLog::class);
    }

    public function scopeForOutlet($query, ?int $outletId)
    {
        if ($outletId === null) {
            return $query;
        }

        return $query->whereHas('warehouse', fn ($warehouse) => $warehouse->where('outlet_id', $outletId));
    }

    public function scopeForCashier($query, ?int $cashierId)
    {
        if ($cashierId === null) {
            return $query;
        }

        return $query->where('cashier_id', $cashierId);
    }

    /**
     * Pastikan transaksi punya token akses publik untuk link share invoice.
     * Hanya menulis bila token memang kosong (transaksi lama pra-fitur token).
     */
    public function ensureAccessToken(): string
    {
        if (empty($this->access_token)) {
            $this->access_token = (string) Str::uuid();
            $this->saveQuietly();
        }

        return (string) $this->access_token;
    }

    public function needsDiscountApproval(): bool
    {
        $threshold = (int) Setting::get('discount_approval_threshold', 0);
        $percentThreshold = (int) Setting::get('discount_approval_percent_threshold', 0);

        if ($threshold > 0 && $this->discount >= $threshold) {
            return true;
        }
        if ($percentThreshold > 0 && $this->grand_total > 0) {
            $percent = ($this->discount / $this->grand_total) * 100;
            if ($percent >= $percentThreshold) {
                return true;
            }
        }

        return false;
    }
}
