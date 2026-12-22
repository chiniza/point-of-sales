<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class DineInSettingsSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'dine_in_enabled' => [
                'value' => '1',
                'description' => 'Activa la función de menú QR para consumo en el local',
            ],
            'dine_in_self_order_enabled' => [
                'value' => '1',
                'description' => 'Permite que el cliente pida directamente desde el menú QR',
            ],
            'dine_in_pay_online_enabled' => [
                'value' => '0',
                'description' => 'Permite el pago en línea desde el menú QR',
            ],
        ] as $key => $attributes) {
            // Crea el ajuste si falta y mantiene la descripción en es-MX en
            // instalaciones existentes, sin pisar el valor ya configurado.
            $setting = Setting::firstOrCreate(['key' => $key], $attributes);

            if ($setting->description !== $attributes['description']) {
                $setting->update(['description' => $attributes['description']]);
            }
        }
    }
}
