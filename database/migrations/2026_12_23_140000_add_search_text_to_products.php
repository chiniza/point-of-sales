<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { if(!Schema::hasColumn('products','search_text')) Schema::table('products',fn(Blueprint $t)=>$t->text('search_text')->nullable()); foreach(\App\Models\Product::with(['brand','category','units'])->cursor() as $p){$p->forceFill(['search_text'=>\App\Services\ProductSearchService::textFor($p)])->saveQuietly();} }
 public function down(): void { if(Schema::hasColumn('products','search_text')) Schema::table('products',fn(Blueprint $t)=>$t->dropColumn('search_text')); }
};
