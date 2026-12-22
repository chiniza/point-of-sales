<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversión cotización → venta: el carrito recuerda de qué cotización
 * salió y el precio unitario cotizado (price_override), para que el
 * checkout cobre lo cotizado y marque la cotización como convertida
 * solo cuando la venta se completa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            if (! Schema::hasColumn('carts', 'quotation_id')) {
                $table->foreignId('quotation_id')->nullable()->constrained()->nullOnDelete();
            }
            if (! Schema::hasColumn('carts', 'price_override')) {
                $table->unsignedBigInteger('price_override')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            if (Schema::hasColumn('carts', 'quotation_id')) {
                $table->dropConstrainedForeignId('quotation_id');
            }
            if (Schema::hasColumn('carts', 'price_override')) {
                $table->dropColumn('price_override');
            }
        });
    }
};
