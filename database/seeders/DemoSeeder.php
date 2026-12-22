<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * DORMIDO (TMHC/MX): datos de demostración del restaurante indonesio
 * original (Cafeatrya). No forma parte de DatabaseSeeder y NO debe
 * correrse en producción ni en la tienda real; solo lo invoca
 * DemoSeeder de forma explícita y optativa. Los textos de ejemplo
 * que queden en indonesio/inglés son datos demo dormidos, no textos
 * de la interfaz.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->command?->info('Restableciendo los datos de la aplicación...');

        app(DemoDatabaseResetter::class)->reset();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->call([
            PermissionSeeder::class,
            RoleSeeder::class,
            PaymentSettingSeeder::class,
            DineInSettingsSeeder::class,
            DemoOutletSeeder::class,
            UserSeeder::class,
            SampleDataSeeder::class,
            OperationalCoreSeeder::class,
            FeatureCoverageSeeder::class,
            FeatureDemoSeeder::class,
        ]);

        Setting::set('app_setup_completed', true);

        app(DemoDatabaseResetter::class)->assertInventoryAggregate();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command?->info('Siembra de datos de demostración completada.');
        $this->command?->info('Administrador: arya@gmail.com / password (superadministrador, todas las sucursales)');
        $this->command?->info('Gerente      : manager@gmail.com / password (Tajurhalang + Cibinong)');
        $this->command?->info('Cajero       : cashier@gmail.com / password (Tajurhalang)');
        $this->command?->info('Barista      : barista@gmail.com / barista2@gmail.com / password (Cibinong, Bogor Tengah)');
    }
}
