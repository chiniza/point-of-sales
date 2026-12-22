<?php

namespace App\Console\Commands;

use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SeedDemoCommand extends Command
{
    protected $signature = 'seed:demo {--force : Omite la confirmación}';

    protected $description = 'Regenera el conjunto demo completo (usuarios, transacciones de ejemplo y datos demo operativos y de funciones)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('La carga de datos demo está desactivada en producción.');

            return self::FAILURE;
        }

        $connection = DB::connection();
        $database = $connection->getDatabaseName();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            $this->error('La carga de datos demo no es compatible con este controlador de base de datos.');

            return self::FAILURE;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $activeSchema = DB::selectOne('SELECT DATABASE() as database_name')->database_name;

            if ($activeSchema !== $database) {
                $this->error('La base de datos configurada no coincide con el esquema MySQL activo; no se restablecerá.');

                return self::FAILURE;
            }
        }

        if (! $this->option('force')) {
            $this->warn("Esto borrará los datos de la aplicación en la base [{$database}] y regenerará el conjunto demo. Los archivos subidos no se eliminan.");

            if (! $this->confirm('¿Continuar?')) {
                $this->info('Cancelado.');

                return self::FAILURE;
            }
        }

        $this->info("Restableciendo y cargando el conjunto demo completo en [{$database}]...");
        $result = $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        if ($result !== self::SUCCESS) {
            return $result;
        }

        $this->newLine();
        $this->info('¡Datos demo regenerados! Accesos (contraseña: "password"):');
        $this->line('  - arya@gmail.com     (superadministrador, todas las sucursales)');
        $this->line('  - manager@gmail.com  (gerente, sucursales MAL + TKB)');
        $this->line('  - cashier@gmail.com  (cajero, sucursal MAL)');

        return self::SUCCESS;
    }
}
