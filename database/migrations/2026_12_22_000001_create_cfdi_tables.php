<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('rfc', 13)->nullable()->index();
            $table->string('razon_social')->nullable();
            $table->string('regimen_fiscal', 3)->nullable();
            $table->string('uso_cfdi', 4)->nullable();
            $table->string('codigo_postal_fiscal', 5)->nullable();
            $table->string('email_facturacion')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('sat_clave_prod_serv', 8)->default('01010101');
            $table->string('sat_clave_unidad', 10)->default('H87');
            $table->string('sat_objeto_imp', 2)->default('02');
        });

        Schema::create('cfdi_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tipo', 1)->default('I'); // I ingreso, P pago (REP)
            $table->boolean('es_global')->default(false);
            $table->string('serie', 10)->nullable();
            $table->string('folio', 40);
            $table->dateTime('fecha');
            $table->string('emisor_rfc', 13);
            $table->string('emisor_nombre');
            $table->string('emisor_regimen', 3);
            $table->string('lugar_expedicion', 5);
            $table->string('receptor_rfc', 13);
            $table->string('receptor_nombre');
            $table->string('receptor_regimen', 3);
            $table->string('receptor_cp', 5);
            $table->string('uso_cfdi', 4);
            $table->string('metodo_pago', 3)->default('PUE');
            $table->string('forma_pago', 2)->nullable();
            $table->string('moneda', 3)->default('MXN');
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('descuento', 14, 2)->default(0);
            $table->decimal('total_impuestos_trasladados', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->string('global_periodicidad', 2)->nullable();
            $table->string('global_meses', 2)->nullable();
            $table->smallInteger('global_anio')->nullable();
            // borrador | pendiente_timbrar | timbrada | cancelada | error
            $table->string('status', 30)->default('pendiente_timbrar')->index();
            $table->string('uuid', 36)->nullable()->unique();
            $table->longText('xml')->nullable();           // XML generado (sin timbrar)
            $table->longText('xml_timbrado')->nullable();  // XML devuelto por el PAC
            $table->string('pac_driver', 30)->nullable();
            $table->json('pac_response')->nullable();
            $table->text('pac_error')->nullable();
            $table->string('cancel_motivo', 2)->nullable();
            $table->string('cancel_folio_sustitucion', 36)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'fecha']);
        });

        Schema::create('cfdi_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cfdi_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_detail_id')->nullable()->constrained()->nullOnDelete();
            $table->string('clave_prod_serv', 8);
            $table->decimal('cantidad', 14, 4);
            $table->string('clave_unidad', 10);
            $table->string('descripcion');
            $table->decimal('valor_unitario', 16, 6);
            $table->decimal('importe', 14, 2);
            $table->decimal('descuento', 14, 2)->default(0);
            $table->string('objeto_imp', 2)->default('02');
            $table->decimal('tax_rate', 6, 4)->default(0.16); // 0.16 o 0
            $table->decimal('tax_base', 14, 2)->default(0);
            $table->decimal('tax_importe', 14, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('cfdi_global_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cfdi_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('cfdi_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cfdi_invoice_id')->constrained()->cascadeOnDelete(); // CFDI tipo P
            $table->dateTime('fecha_pago');
            $table->string('forma_pago', 2);
            $table->string('moneda', 3)->default('MXN');
            $table->decimal('monto', 14, 2);
            $table->string('num_operacion')->nullable();
            $table->timestamps();
        });

        Schema::create('cfdi_payment_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cfdi_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('related_invoice_id')->nullable()->constrained('cfdi_invoices')->nullOnDelete();
            $table->string('uuid_documento', 36)->nullable();
            $table->string('serie')->nullable();
            $table->string('folio')->nullable();
            $table->string('moneda', 3)->default('MXN');
            $table->unsignedInteger('num_parcialidad')->default(1);
            $table->decimal('imp_saldo_ant', 14, 2);
            $table->decimal('imp_pagado', 14, 2);
            $table->decimal('imp_saldo_insoluto', 14, 2);
            $table->string('objeto_imp', 2)->default('02');
            $table->decimal('tax_rate', 6, 4)->default(0.16);
            $table->decimal('tax_base', 14, 2)->default(0);
            $table->decimal('tax_importe', 14, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cfdi_payment_documents');
        Schema::dropIfExists('cfdi_payments');
        Schema::dropIfExists('cfdi_global_tickets');
        Schema::dropIfExists('cfdi_invoice_items');
        Schema::dropIfExists('cfdi_invoices');
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['sat_clave_prod_serv', 'sat_clave_unidad', 'sat_objeto_imp']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['rfc', 'razon_social', 'regimen_fiscal', 'uso_cfdi', 'codigo_postal_fiscal', 'email_facturacion']);
        });
    }
};
