<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            PaymentSettingSeeder::class,
            DineInSettingsSeeder::class,
            VentaPublicoSeeder::class,
            // TMHC/MX: RegionSeeder (regiones de Indonesia) desactivado.
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
