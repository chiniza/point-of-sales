<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los cobros de renta (renta + depósito, devolución de depósito) traen
 * centavos y se postean al turno como movimiento de caja; con amount
 * entero el corte no cuadraba al centavo. Se pasa a decimal el
 * movimiento y los totales del turno que pueden traer centavos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shift_cash_movements', function (Blueprint $table) {
            $table->decimal('amount', 14, 2)->change();
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->decimal('expected_cash', 14, 2)->default(0)->change();
            $table->decimal('cash_difference', 14, 2)->nullable()->change();
            if (Schema::hasColumn('cashier_shifts', 'cash_in_total')) {
                $table->decimal('cash_in_total', 14, 2)->default(0)->change();
            }
            if (Schema::hasColumn('cashier_shifts', 'cash_out_total')) {
                $table->decimal('cash_out_total', 14, 2)->default(0)->change();
            }
        });
    }

    public function down(): void
    {
        Schema::table('shift_cash_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('amount')->change();
        });

        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->unsignedBigInteger('expected_cash')->default(0)->change();
            $table->bigInteger('cash_difference')->nullable()->change();
            if (Schema::hasColumn('cashier_shifts', 'cash_in_total')) {
                $table->unsignedBigInteger('cash_in_total')->default(0)->change();
            }
            if (Schema::hasColumn('cashier_shifts', 'cash_out_total')) {
                $table->unsignedBigInteger('cash_out_total')->default(0)->change();
            }
        });
    }
};
