<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('payment_settings', 'cash_enabled')) {
                $table->boolean('cash_enabled')->default(true);
            }
            if (! Schema::hasColumn('payment_settings', 'card_enabled')) {
                $table->boolean('card_enabled')->default(true);
            }
            if (! Schema::hasColumn('payment_settings', 'card_terminal_provider')) {
                $table->string('card_terminal_provider')->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'card_terminal_id')) {
                $table->string('card_terminal_id')->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'card_commission_rate')) {
                $table->decimal('card_commission_rate', 5, 2)->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'mercado_pago_enabled')) {
                $table->boolean('mercado_pago_enabled')->default(true);
            }
            if (! Schema::hasColumn('payment_settings', 'mercado_pago_public_key')) {
                $table->string('mercado_pago_public_key')->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'mercado_pago_access_token')) {
                $table->text('mercado_pago_access_token')->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'mercado_pago_mode')) {
                $table->string('mercado_pago_mode', 20)->default('test');
            }
            if (! Schema::hasColumn('payment_settings', 'bank_transfer_bank')) {
                $table->string('bank_transfer_bank')->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'bank_transfer_clabe')) {
                $table->string('bank_transfer_clabe', 18)->nullable();
            }
            if (! Schema::hasColumn('payment_settings', 'bank_transfer_holder')) {
                $table->string('bank_transfer_holder')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->dropColumn([
                'cash_enabled', 'card_enabled', 'card_terminal_provider', 'card_terminal_id',
                'card_commission_rate', 'mercado_pago_enabled', 'mercado_pago_public_key',
                'mercado_pago_access_token', 'mercado_pago_mode', 'bank_transfer_bank',
                'bank_transfer_clabe', 'bank_transfer_holder',
            ]);
        });
    }
};
