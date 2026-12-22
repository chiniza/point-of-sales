<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('tax_type', 20)->default('inclusive'); // TMHC/MX: precios con IVA incluido
            $table->decimal('tax_rate', 5, 2)->default(16.00); // TMHC/MX: IVA 16% (0% configurable por producto)
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['tax_type', 'tax_rate']);
        });
    }
};
