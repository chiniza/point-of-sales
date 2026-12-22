<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro de rentas vía cuenta por cobrar (P0-9 residual).
 *
 * - rentals.receivable_id: la renta nueva nace con receivable por
 *   renta + depósito (vencida a la entrega); el cobro se registra con
 *   el flujo existente de receivables (método, cuenta bancaria, usuario
 *   y aprobación por monto). Al devolver/cancelar, RentalService ajusta
 *   el total final (renta + mora + daño / solo mora) contra lo pagado.
 * - receivables.warehouse_id: sucursal de la obligación. Sin esto, una
 *   receivable sin transaction (renta) quedaba fuera del scope por
 *   sucursal y no se podía ver ni cobrar en multi-sucursal. Se rellena
 *   desde la transaction en las existentes.
 *
 * Sin backfill de rentas existentes: pudieron cobrarse fuera del
 * sistema y crearles deuda sería inventarla. Solo rentas nuevas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('receivables') && ! Schema::hasColumn('receivables', 'warehouse_id')) {
            Schema::table('receivables', function (Blueprint $table) {
                $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            });
        }

        if (Schema::hasTable('receivables')
            && Schema::hasColumn('receivables', 'warehouse_id')
            && Schema::hasTable('transactions')) {
            DB::statement(
                'UPDATE receivables SET warehouse_id = '
                .'(SELECT warehouse_id FROM transactions WHERE transactions.id = receivables.transaction_id) '
                .'WHERE transaction_id IS NOT NULL AND warehouse_id IS NULL'
            );
        }

        if (Schema::hasTable('rentals') && ! Schema::hasColumn('rentals', 'receivable_id')) {
            Schema::table('rentals', function (Blueprint $table) {
                $table->foreignId('receivable_id')->nullable()->constrained()->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rentals') && Schema::hasColumn('rentals', 'receivable_id')) {
            Schema::table('rentals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('receivable_id');
            });
        }

        if (Schema::hasTable('receivables') && Schema::hasColumn('receivables', 'warehouse_id')) {
            Schema::table('receivables', function (Blueprint $table) {
                $table->dropConstrainedForeignId('warehouse_id');
            });
        }
    }
};
