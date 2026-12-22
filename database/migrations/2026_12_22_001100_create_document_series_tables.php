<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Series/folios por sucursal (warehouse = sucursal operativa).
 *
 * document_series: configuración editable (prefijo + siguiente número)
 * por sucursal+tipo. document_folio_allocations: bitácora de cada folio
 * asignado; sus índices únicos son la garantía final anti-duplicado:
 * único por sucursal+tipo+prefijo+número y único el folio completo
 * (las columnas folio de los documentos ya son únicas globales).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('prefix', 30);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->unsignedBigInteger('last_number')->nullable();
            $table->unsignedTinyInteger('padding')->default(6);
            $table->timestamps();
            $table->unique(['warehouse_id', 'document_type']);
        });

        Schema::create('document_folio_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_series_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 40);
            $table->string('prefix', 30);
            $table->unsignedBigInteger('number');
            $table->string('folio', 60)->unique();
            $table->timestamps();
            $table->unique(
                ['warehouse_id', 'document_type', 'prefix', 'number'],
                'folio_allocations_unique_tuple'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_folio_allocations');
        Schema::dropIfExists('document_series');
    }
};
