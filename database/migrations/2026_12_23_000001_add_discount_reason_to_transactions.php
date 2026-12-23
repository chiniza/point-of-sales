<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transactions', 'discount_reason')) {
            Schema::table('transactions', function (Blueprint $table) {
                // Motivo obligatorio del descuento manual (POS): sin
                // motivo no hay descuento, quede registrado en la venta.
                $table->string('discount_reason')->nullable()->after('discount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('transactions', 'discount_reason')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropColumn('discount_reason');
            });
        }
    }
};
