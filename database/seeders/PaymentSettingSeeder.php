<?php

namespace Database\Seeders;

use App\Models\PaymentSetting;
use Illuminate\Database\Seeder;

class PaymentSettingSeeder extends Seeder
{
    /**
     * Ejecuta la siembra de la base de datos.
     */
    public function run(): void
    {
        PaymentSetting::firstOrCreate([], [
            'default_gateway' => 'cash',
            'midtrans_enabled' => false,
            'xendit_enabled' => false,
            'xendit_callback_token' => null,
        ]);
    }
}
