<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El cliente genérico "Venta a Público" (VentaPublicoSeeder) y clientes
     * eventuales no tienen teléfono ni dirección: con no_telp/address
     * NOT NULL sin default, el insert tronaba en producción con
     * "Field 'no_telp' doesn't have a default value".
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->bigInteger('no_telp')->nullable()->change();
            $table->text('address')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rollback falla si algún cliente tiene NULL en estas columnas.
        // Rellénalos antes de revertir.
        Schema::table('customers', function (Blueprint $table) {
            $table->bigInteger('no_telp')->nullable(false)->change();
            $table->text('address')->nullable(false)->change();
        });
    }
};
