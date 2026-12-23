<?php

namespace App\Services;

use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp por sucursal: cada outlet tiene su propia cuenta/número/sesión
 * en el gateway Node (whatsapp-service/, whatsapp-web.js NO oficial).
 *
 * Resolución de cuenta:
 *  - Con sucursal: solo vale su configuración PROPIA (settings con su
 *    outlet_id). Una sucursal sin configurar NO hereda la cuenta global ni
 *    la de otra sucursal: no envía (fail-closed) hasta vincular su número.
 *    La única herencia es la URL del servicio (mismo proceso multi-sesión).
 *  - Sin sucursal: cuenta global/respaldo histórica, sesión "default".
 *    La migración copia esa cuenta a la sucursal principal conservando la
 *    sesión "default" (no hay que re-escanear su QR).
 */
class WhatsAppService
{
    public const GLOBAL_SESSION = 'default';

    /**
     * Cuenta resuelta para una sucursal (o la global si $outlet es null).
     *
     * @return array{outlet_id: int|null, session_id: string, service_url: string|null,
     *               phone: string|null, enabled: bool, auto_invoice: bool,
     *               auto_reminder: bool, auto_quotation: bool, configured: bool}
     */
    public function accountFor(?Outlet $outlet = null): array
    {
        if (! $outlet) {
            return [
                'outlet_id' => null,
                'session_id' => Setting::get('wa_session_id') ?: self::GLOBAL_SESSION,
                'service_url' => $this->baseUrl(null),
                'phone' => Setting::get('wa_phone'),
                'enabled' => Setting::getBool('wa_enabled', false),
                'auto_invoice' => Setting::getBool('wa_auto_invoice', false),
                'auto_reminder' => Setting::getBool('wa_auto_reminder', false),
                'auto_quotation' => Setting::getBool('wa_auto_quotation', false),
                'configured' => Setting::get('wa_enabled') !== null,
            ];
        }

        return [
            'outlet_id' => $outlet->id,
            // Sesión propia siempre: la migrada conserva "default", las demás
            // "outlet-{id}". Nunca se hereda la sesión de otra cuenta.
            'session_id' => Setting::getForOutletOnly('wa_session_id', $outlet) ?: 'outlet-'.$outlet->id,
            'service_url' => $this->baseUrl($outlet),
            'phone' => Setting::getForOutletOnly('wa_phone', $outlet),
            'enabled' => Setting::getBoolForOutletOnly('wa_enabled', $outlet, false),
            'auto_invoice' => Setting::getBoolForOutletOnly('wa_auto_invoice', $outlet, false),
            'auto_reminder' => Setting::getBoolForOutletOnly('wa_auto_reminder', $outlet, false),
            'auto_quotation' => Setting::getBoolForOutletOnly('wa_auto_quotation', $outlet, false),
            'configured' => Setting::hasForOutlet('wa_enabled', $outlet),
        ];
    }

    public function sessionIdFor(?Outlet $outlet = null): string
    {
        return $this->accountFor($outlet)['session_id'];
    }

    /** Sucursal dueña de un almacén (donde se vendió/cotizó). */
    public function outletForWarehouse(?int $warehouseId): ?Outlet
    {
        if (! $warehouseId) {
            return null;
        }

        $outletId = Warehouse::whereKey($warehouseId)->value('outlet_id');

        return $outletId ? Outlet::find($outletId) : null;
    }

    private function baseUrl(?Outlet $outlet = null): ?string
    {
        // La URL sí puede heredarse: un solo proceso Node atiende todas las
        // sesiones. Orden: sucursal -> global -> WA_SERVICE_URL del .env.
        $url = Setting::getForOutlet('wa_service_url', $outlet)
            ?: config('services.whatsapp.service_url');

        return $url ? rtrim((string) $url, '/') : null;
    }

    /**
     * Shared secret for the Node WhatsApp service (X-Service-Token header).
     */
    private function serviceToken(): ?string
    {
        $token = config('services.whatsapp.service_token') ?: env('WA_SERVICE_TOKEN');

        return filled($token) ? (string) $token : null;
    }

    private function request(?Outlet $outlet = null)
    {
        $request = Http::timeout(15);

        if ($token = $this->serviceToken()) {
            $request = $request->withHeaders(['X-Service-Token' => $token]);
        }

        return $request;
    }

    /** ¿Esta sucursal tiene su WhatsApp activo y con servicio configurado? */
    public function isAvailable(?Outlet $outlet = null): bool
    {
        $account = $this->accountFor($outlet);

        return $account['enabled'] && $account['service_url'] !== null;
    }

    /**
     * Causa en español cuando el gateway no responde bien, para que la UI
     * diga qué pasa (token, servicio caído…) y no solo "no conectado".
     *
     * @return array{error_code: string, error: string}
     */
    private function gatewayError(?int $httpStatus = null, ?array $body = null): array
    {
        return match (true) {
            $httpStatus === 401 => [
                'error_code' => 'unauthorized',
                'error' => 'El token de WhatsApp no coincide: revisa que WA_SERVICE_TOKEN sea el mismo en la app y en el servicio whatsapp de Dokploy, y redespliega.',
            ],
            $httpStatus === 503 && ($body['code'] ?? null) === 'token_not_configured' => [
                'error_code' => 'token_not_configured',
                'error' => 'El servicio de WhatsApp no tiene configurado WA_SERVICE_TOKEN: defínelo en Dokploy (el mismo valor en la app y en el servicio whatsapp) y redespliega.',
            ],
            $httpStatus === 503 => [
                'error_code' => 'service_unavailable',
                'error' => 'El servicio de WhatsApp no está disponible (503): revisa que el contenedor whatsapp esté corriendo en Dokploy.',
            ],
            $httpStatus !== null => [
                'error_code' => 'gateway_error',
                'error' => "El servicio de WhatsApp respondió con error {$httpStatus}: revisa los logs del contenedor whatsapp en Dokploy.",
            ],
            default => [
                'error_code' => 'unreachable',
                'error' => 'No se pudo contactar el servicio de WhatsApp: puede estar caído o la URL es incorrecta. Revisa el contenedor whatsapp en Dokploy.',
            ],
        };
    }

    /** Error de configuración local (sin URL o sin token) o null si se puede llamar. */
    private function localConfigError(array $account): ?array
    {
        if (! $account['service_url']) {
            return [
                'error_code' => 'service_url_missing',
                'error' => 'La URL del servicio de WhatsApp no está configurada (WA_SERVICE_URL). En Dokploy debe ser http://whatsapp:3001.',
            ];
        }

        if (! $this->serviceToken()) {
            return [
                'error_code' => 'token_missing',
                'error' => 'Falta WA_SERVICE_TOKEN en la app: defínelo en Dokploy con el mismo valor que en el servicio whatsapp y redespliega.',
            ];
        }

        return null;
    }

    public function status(?Outlet $outlet = null): array
    {
        $account = $this->accountFor($outlet);
        $base = ['connected' => false, 'phone' => null, 'qr' => null, 'starting' => false, 'session' => $account['session_id']];

        if ($error = $this->localConfigError($account)) {
            return array_merge($base, $error);
        }

        try {
            $res = $this->request($outlet)->timeout(5)->get($account['service_url'].'/status', [
                'session' => $account['session_id'],
            ]);

            return $res->successful()
                ? array_merge($base, ['error' => null, 'error_code' => null], $res->json() ?? [])
                : array_merge($base, $this->gatewayError($res->status(), $res->json()));
        } catch (\Exception $e) {
            return array_merge($base, $this->gatewayError());
        }
    }

    public function start(?Outlet $outlet = null): array
    {
        $account = $this->accountFor($outlet);

        if ($error = $this->localConfigError($account)) {
            return array_merge(['status' => false, 'session' => $account['session_id']], $error);
        }

        try {
            $res = $this->request($outlet)->timeout(10)->post($account['service_url'].'/start', [
                'session' => $account['session_id'],
            ]);

            return $res->successful()
                ? array_merge(['error' => null, 'error_code' => null], $res->json() ?? ['status' => false])
                : array_merge(['status' => false, 'session' => $account['session_id']], $this->gatewayError($res->status(), $res->json()));
        } catch (\Exception $e) {
            return array_merge(['status' => false, 'session' => $account['session_id']], $this->gatewayError());
        }
    }

    /**
     * Envía desde la cuenta de la sucursal indicada (o la global/respaldo).
     * No revisa `enabled`: eso lo deciden los flujos automáticos/manuales;
     * aquí solo transporte. Sin sesión vinculada el gateway responde 409.
     */
    public function send(string $target, string $message, ?Outlet $outlet = null): bool
    {
        $account = $this->accountFor($outlet);
        if (! $account['service_url']) {
            return false;
        }

        try {
            $res = $this->request($outlet)->post($account['service_url'].'/send', [
                'session' => $account['session_id'],
                'target' => $target,
                'message' => $message,
            ]);

            return $res->successful() && ($res->json()['status'] ?? false);
        } catch (\Exception $e) {
            return false;
        }
    }

    public function disconnect(?Outlet $outlet = null): bool
    {
        $account = $this->accountFor($outlet);
        if (! $account['service_url']) {
            return false;
        }

        try {
            $res = $this->request($outlet)->timeout(10)->post($account['service_url'].'/disconnect', [
                'session' => $account['session_id'],
            ]);

            return $res->successful();
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Normaliza un teléfono a dígitos internacionales (México por defecto),
     * igual que whatsapp-service/lib.js. Null si no parece válido.
     */
    public static function normalizePhone(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10) {
            return '52'.$digits;
        }
        if (strlen($digits) === 13 && str_starts_with($digits, '521')) {
            return '52'.substr($digits, 3);
        }

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? $digits : null;
    }
}
