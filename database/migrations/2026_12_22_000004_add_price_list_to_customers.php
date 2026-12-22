<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'price_list_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->foreignId('price_list_id')->nullable()->constrained('price_lists')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('price_lists')) {
            return;
        }

        $now = now();
        $lists = [
            [
                // Lista por defecto: aplica a todos (incl. Venta a Público)
                // con prioridad baja para que cualquier otra lista gane.
                // Sin renglones cobra el precio base del producto.
                'name' => 'Menudeo',
                'slug' => 'menudeo',
                'customer_scope' => 'all',
                'priority' => -100,
                'notes' => 'Lista por defecto (menudeo). Sin precio en la lista se cobra el precio base del producto.',
            ],
            [
                // Solo por asignación directa al cliente: scope segment sin
                // segmento nunca se aplica sola por scope/segmento.
                'name' => 'Mayoreo',
                'slug' => 'mayoreo',
                'customer_scope' => 'segment',
                'priority' => 100,
                'notes' => 'Asignación manual por cliente; no se aplica automáticamente.',
            ],
        ];

        foreach ($lists as $list) {
            $row = [
                ...$list,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if (Schema::hasColumn('price_lists', 'outlet_id')) {
                $row['outlet_id'] = null;
            }
            if (Schema::hasColumn('price_lists', 'customer_segment_id')) {
                $row['customer_segment_id'] = null;
            }
            // Idempotente por slug único: no pisa listas ya editadas.
            DB::table('price_lists')->insertOrIgnore($row);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('customers', 'price_list_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropForeign(['price_list_id']);
                $table->dropColumn('price_list_id');
            });
        }
        // Las listas Menudeo/Mayoreo no se borran: pueden tener precios
        // cargados o transacciones que las referencian.
    }
};
