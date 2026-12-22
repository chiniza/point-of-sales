<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp por sucursal: cada outlet con su propia cuenta/número/sesión.
 *
 * Idempotente y sin romper la instalación actual:
 *  - La cuenta global existente (settings wa_* con outlet_id null) se COPIA
 *    a la sucursal principal (primera activa que vende) solo en las claves
 *    que esa sucursal aún no tenga, conservando la sesión histórica
 *    "default" para no re-escanear el QR ya vinculado.
 *  - Las filas globales se quedan como respaldo (cuenta sin sucursal).
 *  - Las demás sucursales quedan sin configurar (apagadas) hasta que se
 *    vincule su propio número en Configuración > WhatsApp; no se activa
 *    nada nuevo ni se comparte la cuenta entre sucursales.
 *  - Si no hay sucursales o no hay cuenta global, no hace nada.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $keys = [
        'wa_service_url',
        'wa_enabled',
        'wa_auto_reminder',
        'wa_auto_invoice',
        'wa_auto_quotation',
        'wa_phone',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('settings') || ! Schema::hasTable('outlets')
            || ! Schema::hasColumn('settings', 'outlet_id')) {
            return;
        }

        $global = DB::table('settings')
            ->whereNull('outlet_id')
            ->whereIn('key', $this->keys)
            ->pluck('value', 'key');

        if ($global->isEmpty()) {
            return;
        }

        $primaryOutletId = DB::table('outlets')
            ->where('is_active', true)
            ->orderByDesc('is_sales_enabled')
            ->orderBy('id')
            ->value('id');

        if (! $primaryOutletId) {
            return;
        }

        foreach ($global as $key => $value) {
            $exists = DB::table('settings')
                ->where('key', $key)
                ->where('outlet_id', $primaryOutletId)
                ->exists();

            if (! $exists) {
                DB::table('settings')->insert([
                    'key' => $key,
                    'outlet_id' => $primaryOutletId,
                    'value' => $value,
                    'description' => 'WhatsApp de la sucursal (migrado de la cuenta global)',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Setting cachea para siempre (rememberForever): sin limpiar, la app
        // seguiría viendo el null anterior a la copia.
        foreach ([...$this->keys, 'wa_session_id'] as $key) {
            Cache::forget('setting:'.$key.':'.$primaryOutletId);
        }

        // La sucursal principal conserva la sesión ya vinculada ("default",
        // carpeta session/session del gateway). Las demás usan outlet-{id}.
        $hasSession = DB::table('settings')
            ->where('key', 'wa_session_id')
            ->where('outlet_id', $primaryOutletId)
            ->exists();

        if (! $hasSession) {
            DB::table('settings')->insert([
                'key' => 'wa_session_id',
                'outlet_id' => $primaryOutletId,
                'value' => 'default',
                'description' => 'Sesión de WhatsApp de la sucursal (histórica/global)',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // No se borra nada: la cuenta global sigue intacta y las copias por
        // sucursal son configuración válida aunque se revierta el código.
    }
};
