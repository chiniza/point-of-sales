<?php

namespace App\Models;

use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\Concerns\HasDateRangeScope;
use App\Models\Concerns\HasWarehouseScope;
use App\Services\WhatsAppNotificationService;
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

        static::creating(function ($transaction) {
            // Comisión de vendedor: por defecto el cajero en sesión; se guarda
            // snapshot del % para que cambios futuros no alteren ventas pasadas.
            $transaction->salesperson_id ??= $transaction->cashier_id;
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
        'customer_id',
        'invoice',
        'client_uuid',
        'sync_fingerprint',
        'cash',
        'change',
        'discount',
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
        'bank_account_id' => 'integer',
        'tax_rate' => 'decimal:2',
        'tax_total' => 'integer',
        'discount_approved_at' => 'datetime',
        'payment_status' => PaymentStatus::class,
        'order_type' => OrderType::class,
    ];

    /** Base comisionable: subtotal sin IVA (precios con IVA incluido; 0% = precio completo), sin envío. Descuentos ya vienen en grand_total. */
    public function commissionableBase(): float
    {
        return max(0, (float) ($this->grand_total ?? 0) - (float) ($this->tax_total ?? 0) - (float) ($this->shipping_cost ?? 0));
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
