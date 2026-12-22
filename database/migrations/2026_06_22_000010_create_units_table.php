<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name', 50);
            $table->string('symbol', 10);
            $table->timestamps();
        });

        DB::table('units')->insert([
            ['code' => 'PCS', 'name' => 'Pieza', 'symbol' => 'pza', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'BOX', 'name' => 'Caja', 'symbol' => 'caja', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'KARTON', 'name' => 'Cartón', 'symbol' => 'ctn', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'KG', 'name' => 'Kilogramo', 'symbol' => 'kg', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'LITER', 'name' => 'Litro', 'symbol' => 'l', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'METER', 'name' => 'Metro', 'symbol' => 'm', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'PAK', 'name' => 'Paquete', 'symbol' => 'paq', 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'DUS', 'name' => 'Caja chica', 'symbol' => 'caja chica', 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
