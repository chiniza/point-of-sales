<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cfdi_invoices', function (Blueprint $table) {
            // Correo al que se envía el CFDI ya timbrado (XML + PDF).
            // Sin esto, el correo capturado en autofactura se perdía
            // cuando la venta era de Venta a Público.
            if (! Schema::hasColumn('cfdi_invoices', 'receptor_email')) {
                $table->string('receptor_email')->nullable()->after('receptor_cp');
            }
            // Red final contra folios duplicados por concurrencia
            // (el servicio además bloquea la última factura de la serie).
            $table->unique(['serie', 'folio'], 'cfdi_invoices_serie_folio_unique');
        });
    }

    public function down(): void
    {
        Schema::table('cfdi_invoices', function (Blueprint $table) {
            $table->dropUnique('cfdi_invoices_serie_folio_unique');
            if (Schema::hasColumn('cfdi_invoices', 'receptor_email')) {
                $table->dropColumn('receptor_email');
            }
        });
    }
};
