<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('delivery_type')->nullable()->after('courier'); // local|parcel
            $table->string('recipient_name')->nullable();
            $table->string('recipient_phone', 30)->nullable();
            $table->string('delivery_street')->nullable();
            $table->string('delivery_colonia')->nullable();
            $table->string('delivery_municipio')->nullable();
            $table->string('delivery_estado')->nullable();
            $table->string('delivery_cp', 10)->nullable();
            $table->string('tracking_number')->nullable();
            $table->integer('delivery_shipping_cost')->default(0); // registrado; local no suma
            $table->boolean('shipping_included_in_total')->default(false);
        });
    }
    public function down(): void {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['delivery_type','recipient_name','recipient_phone','delivery_street','delivery_colonia','delivery_municipio','delivery_estado','delivery_cp','tracking_number','delivery_shipping_cost','shipping_included_in_total']);
        });
    }
};
