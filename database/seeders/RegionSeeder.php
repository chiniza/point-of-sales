<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Laravolt\Indonesia\Seeds\CitiesSeeder;
use Laravolt\Indonesia\Seeds\DistrictsSeeder;
use Laravolt\Indonesia\Seeds\ProvincesSeeder;
use Laravolt\Indonesia\Seeds\VillagesSeeder;

class RegionSeeder extends Seeder
{
    /**
     * DORMIDO (TMHC/MX): siembra las regiones administrativas de Indonesia
     * (provincia/ciudad/distrito/aldea) desde los CSV del paquete
     * laravolt/indonesia. Está desactivado en DatabaseSeeder; no correrlo
     * en la tienda mexicana.
     */
    public function run(): void
    {
        $this->call([
            ProvincesSeeder::class,
            CitiesSeeder::class,
            DistrictsSeeder::class,
            VillagesSeeder::class,
        ]);
    }
}
