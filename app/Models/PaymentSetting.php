<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentSetting extends Model
{
    use HasFactory;

    public const GATEWAY_MIDTRANS = 'midtrans';

    public const GATEWAY_XENDIT = 'xendit';

    public const GATEWAY_BANK_TRANSFER = 'bank_transfer';

    public const GATEWAY_MERCADO_PAGO = 'mercado_pago';

    public const SECRET_FIELDS = [
        'midtrans_server_key',
        'xendit_secret_key',
        'xendit_callback_token',
        'mercado_pago_access_token',
    ];

    protected $fillable = [
        'default_gateway',
        'outlet_id',
        'bank_transfer_enabled',
        'midtrans_enabled',
        'midtrans_server_key',
        'midtrans_client_key',
        'midtrans_production',
        'xendit_enabled',
        'xendit_secret_key',
        'xendit_public_key',
        'xendit_callback_token',
        'xendit_production',
        'cash_enabled',
        'card_enabled',
        'card_terminal_provider',
        'card_terminal_id',
        'card_commission_rate',
        'mercado_pago_enabled',
        'mercado_pago_public_key',
        'mercado_pago_access_token',
        'mercado_pago_mode',
        'bank_transfer_bank',
        'bank_transfer_clabe',
        'bank_transfer_holder',
    ];

    protected $casts = [
        'outlet_id' => 'integer',
        'bank_transfer_enabled' => 'boolean',
        'midtrans_enabled' => 'boolean',
        'midtrans_production' => 'boolean',
        'xendit_enabled' => 'boolean',
        'xendit_production' => 'boolean',
        'midtrans_server_key' => 'encrypted',
        'xendit_secret_key' => 'encrypted',
        'xendit_callback_token' => 'encrypted',
        'cash_enabled' => 'boolean',
        'card_enabled' => 'boolean',
        'card_commission_rate' => 'decimal:2',
        'mercado_pago_enabled' => 'boolean',
        'mercado_pago_access_token' => 'encrypted',
    ];

    public static function forOutlet(?Outlet $outlet): ?self
    {
        if ($outlet) {
            $scoped = static::where('outlet_id', $outlet->id)->first();
            if ($scoped) {
                return $scoped;
            }
        }

        return static::whereNull('outlet_id')->first();
    }

    public static function forOutletOrCreate(?Outlet $outlet): self
    {
        if (! $outlet) {
            return static::firstOrCreate([], ['default_gateway' => 'cash']);
        }

        $scoped = static::where('outlet_id', $outlet->id)->first();
        if ($scoped) {
            return $scoped;
        }

        $setting = static::whereNull('outlet_id')->first();
        if ($setting) {
            $scoped = $setting->replicate();
            $scoped->outlet_id = $outlet->id;
            $scoped->save();

            return $scoped;
        }

        return static::create(['default_gateway' => 'cash', 'outlet_id' => $outlet->id]);
    }

    public function isMethodEnabled(string $method): bool
    {
        return match ($method) {
            'cash' => $this->cash_enabled ?? true,
            TransactionTender::METHOD_CARD => $this->card_enabled ?? true,
            self::GATEWAY_BANK_TRANSFER => (bool) $this->bank_transfer_enabled,
            self::GATEWAY_MERCADO_PAGO => $this->mercado_pago_enabled ?? true,
            default => false,
        };
    }

    public function enabledGateways(?Outlet $outlet = null): array
    {
        $gateways = [];

        if ($this->isMethodEnabled('cash')) {
            $gateways[] = ['value' => 'cash', 'label' => 'Efectivo', 'description' => 'Pago en efectivo.'];
        }
        if ($this->isMethodEnabled(TransactionTender::METHOD_CARD)) {
            $gateways[] = [
                'value' => TransactionTender::METHOD_CARD,
                'label' => 'Tarjeta',
                'description' => $this->card_terminal_provider
                    ? 'Terminal '.$this->card_terminal_provider.'.'
                    : 'Pago con tarjeta en terminal.',
            ];
        }
        if ($this->isBankTransferReady($outlet)) {
            $gateways[] = [
                'value' => self::GATEWAY_BANK_TRANSFER,
                'label' => 'Transferencia bancaria',
                'description' => 'Pago manual por transferencia bancaria.',
            ];
        }
        if ($this->isMethodEnabled(self::GATEWAY_MERCADO_PAGO)) {
            $gateways[] = [
                'value' => TransactionTender::METHOD_MERCADO_PAGO,
                'label' => 'Mercado Pago',
                'description' => 'Pago registrado vía Mercado Pago.',
            ];
        }

        return $gateways;
    }

    /** Configuración segura para UI/API: nunca expone el access token. */
    public function toSettingsArray(): array
    {
        return [
            'default_gateway' => $this->default_gateway,
            'cash_enabled' => $this->isMethodEnabled('cash'),
            'card_enabled' => $this->isMethodEnabled('card'),
            'card_terminal_provider' => $this->card_terminal_provider,
            'card_terminal_id' => $this->card_terminal_id,
            'card_commission_rate' => $this->card_commission_rate !== null ? (float) $this->card_commission_rate : null,
            'bank_transfer_enabled' => (bool) $this->bank_transfer_enabled,
            'bank_transfer_bank' => $this->bank_transfer_bank,
            'bank_transfer_clabe' => $this->bank_transfer_clabe,
            'bank_transfer_holder' => $this->bank_transfer_holder,
            'mercado_pago_enabled' => $this->isMethodEnabled('mercado_pago'),
            'mercado_pago_public_key' => $this->mercado_pago_public_key,
            'mercado_pago_access_token_configured' => filled($this->mercado_pago_access_token),
            'mercado_pago_access_token_masked' => $this->maskedSecret('mercado_pago_access_token'),
            'mercado_pago_mode' => $this->mercado_pago_mode ?: 'test',
        ];
    }

    public function toAuditArray(): array
    {
        $data = $this->toSettingsArray();
        if (filled($data['bank_transfer_clabe'])) {
            $data['bank_transfer_clabe'] = '••••'.substr($data['bank_transfer_clabe'], -4);
        }

        return $data;
    }

    /** Aplica solo claves presentes; token en blanco conserva el guardado. */
    public function applySettings(array $data): void
    {
        $fields = [
            'default_gateway', 'cash_enabled', 'card_enabled', 'card_terminal_provider',
            'card_terminal_id', 'card_commission_rate', 'bank_transfer_enabled',
            'bank_transfer_bank', 'bank_transfer_clabe', 'bank_transfer_holder',
            'mercado_pago_enabled', 'mercado_pago_public_key', 'mercado_pago_mode',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $this->{$field} = $data[$field];
            }
        }
        if (! empty($data['mercado_pago_clear_access_token'])) {
            $this->mercado_pago_access_token = null;
        } elseif (filled($data['mercado_pago_access_token'] ?? null)) {
            $this->mercado_pago_access_token = $data['mercado_pago_access_token'];
        }
        // Pasarelas indonesias retiradas.
        $this->midtrans_enabled = false;
        $this->xendit_enabled = false;
        $this->save();
    }

    /**
     * Check if bank transfer is ready (enabled and has active bank accounts)
     */
    public function isBankTransferReady(?Outlet $outlet = null): bool
    {
        return $this->bank_transfer_enabled && (filled($this->bank_transfer_clabe) || BankAccount::active()->forOutlet($outlet)->exists());
    }

    public function isGatewayReady(string $gateway): bool
    {
        return match ($gateway) {
            self::GATEWAY_BANK_TRANSFER => $this->isBankTransferReady(),
            self::GATEWAY_MIDTRANS => $this->midtrans_enabled
            && filled($this->resolvedSecret('midtrans_server_key'))
            && filled($this->midtrans_client_key),
            self::GATEWAY_XENDIT => $this->xendit_enabled
            && filled($this->resolvedSecret('xendit_secret_key'))
            && filled($this->xendit_public_key),
            self::GATEWAY_MERCADO_PAGO => $this->isMethodEnabled(self::GATEWAY_MERCADO_PAGO),
            default => false,
        };
    }

    public function midtransConfig(): array
    {
        return [
            'enabled' => $this->isGatewayReady(self::GATEWAY_MIDTRANS),
            'server_key' => $this->resolvedSecret('midtrans_server_key'),
            'client_key' => $this->midtrans_client_key,
            'is_production' => $this->midtrans_production,
        ];
    }

    public function xenditConfig(): array
    {
        return [
            'enabled' => $this->isGatewayReady(self::GATEWAY_XENDIT),
            'secret_key' => $this->resolvedSecret('xendit_secret_key'),
            'public_key' => $this->xendit_public_key,
            'callback_token' => $this->resolvedSecret('xendit_callback_token'),
            'is_production' => $this->xendit_production,
        ];
    }

    public function resolvedSecret(string $field): ?string
    {
        $envValue = $this->envSecretValue($field);

        if (filled($envValue)) {
            return $envValue;
        }

        return $this->getAttributeValue($field);
    }

    public function secretSource(string $field): string
    {
        if (filled($this->envSecretValue($field))) {
            return 'env';
        }

        if (filled($this->getAttributeValue($field))) {
            return 'database';
        }

        return 'none';
    }

    public function secretConfigured(string $field): bool
    {
        return filled($this->resolvedSecret($field));
    }

    public function secretManagedByEnvironment(string $field): bool
    {
        return $this->secretSource($field) === 'env';
    }

    public function maskedSecret(string $field): ?string
    {
        $value = $this->resolvedSecret($field);

        if (blank($value)) {
            return null;
        }

        $length = strlen($value);

        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        return str_repeat('•', max($length - 4, 4)).substr($value, -4);
    }

    public function paymentSettingSources(): array
    {
        return [
            'midtrans_server_key' => $this->secretMetadata('midtrans_server_key'),
            'xendit_secret_key' => $this->secretMetadata('xendit_secret_key'),
            'xendit_callback_token' => $this->secretMetadata('xendit_callback_token'),
            'mercado_pago_access_token' => $this->secretMetadata('mercado_pago_access_token'),
        ];
    }

    private function secretMetadata(string $field): array
    {
        return [
            'source' => $this->secretSource($field),
            'configured' => $this->secretConfigured($field),
            'managed_by_environment' => $this->secretManagedByEnvironment($field),
            'masked' => $this->maskedSecret($field),
        ];
    }

    private function envSecretValue(string $field): ?string
    {
        return match ($field) {
            'midtrans_server_key' => config('services.midtrans.server_key'),
            'xendit_secret_key' => config('services.xendit.secret_key'),
            'xendit_callback_token' => config('services.xendit.callback_token'),
            default => null,
        };
    }
}
