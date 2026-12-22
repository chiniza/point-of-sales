<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // Fecha real de cobro completo: comisión/meta se atribuyen a este
            // periodo, no al de creación (crédito cobrado después).
            $table->timestamp('paid_at')->nullable()->index();
            // Snapshot al vender: base comisionable sin IVA y sin envío, ya
            // con descuentos, y el IVA exacto a centavos (tax_total sigue
            // siendo el entero en pesos que muestra el ticket). En ventas
            // anteriores quedan null y la base se deriva con la fórmula
            // legacy (tax_total pre-descuento).
            $table->decimal('commissionable_base', 14, 2)->nullable();
            $table->decimal('tax_total_exact', 14, 2)->nullable();
        });

        // Ventas ya pagadas: el mejor dato histórico es su creación.
        DB::table('transactions')
            ->where('payment_status', 'paid')
            ->whereNull('paid_at')
            ->update(['paid_at' => DB::raw('created_at')]);

        // REP: un DoctoRelacionado puede traer varios traslados (16% y 0%
        // en la misma factura); la tabla de documentos solo guardaba uno.
        Schema::create('cfdi_payment_document_taxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cfdi_payment_document_id')->constrained()->cascadeOnDelete();
            $table->decimal('tax_rate', 6, 4)->default(0); // 0.16 o 0
            $table->decimal('tax_base', 14, 2)->default(0);
            $table->decimal('tax_importe', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cfdi_payment_document_taxes');
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['paid_at', 'commissionable_base', 'tax_total_exact']);
        });
    }
};
