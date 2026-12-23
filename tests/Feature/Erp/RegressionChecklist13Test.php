<?php
namespace Tests\Feature\Erp;
use App\Models\{Brand,Category,Outlet,PaymentSetting,Product,Unit,Warehouse};
use App\Services\{PaymentMethodPolicy,ProductSearchService};
use Database\Seeders\{PermissionSeeder,RoleSeeder,UserSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class RegressionChecklist13Test extends TestCase { use RefreshDatabase;
 public function test_search_accents_brand_box_ean_and_unit_sku(): void { $this->seed([PermissionSeeder::class,RoleSeeder::class,UserSeeder::class]); $cat=Category::create(['name'=>'Ortopedia','image'=>'x','description'=>'x']); $brand=Brand::create(['name'=>'Megalabs']); $wh=Warehouse::create(['code'=>'VHA','name'=>'Vista Hermosa','type'=>'branch','is_active'=>true]); $p=Product::create(['title'=>'Collarín blando','sku'=>'COL-1','barcode'=>'750111','image'=>'x','description'=>'x','category_id'=>$cat->id,'brand_id'=>$brand->id,'buy_price'=>10,'sell_price'=>20,'stock'=>12,'tax_rate'=>0]); $p->warehouses()->attach($wh->id,['stock'=>12]); $u=Unit::create(['code'=>'CAJA','name'=>'Caja x12','symbol'=>'caja']); $p->units()->attach($u->id,['is_base'=>false,'conversion_factor'=>12,'buy_price'=>100,'sell_price'=>200,'barcode'=>'750999','sku_suffix'=>'-C12']); $p->refreshSearchText(); $svc=app(ProductSearchService::class); foreach(['collarin','Megalabs','750999','COL-1-C12','ortopedia collarin'] as $term){ $this->assertTrue($svc->apply(Product::query(),$term)->whereKey($p->id)->exists(),$term); } $found=$svc->findByCode('750999',$wh->id); $this->assertSame($p->id,$found[0]->id); $this->assertSame($u->id,$found[1]->id); }
 public function test_payment_policy_disabled_and_transfer_account(): void { $outlet=Outlet::create(['code'=>'VH','name'=>'Vista Hermosa','is_active'=>true,'is_sales_enabled'=>true]); PaymentSetting::create(['outlet_id'=>$outlet->id,'default_gateway'=>'cash','cash_enabled'=>true,'card_enabled'=>false,'mercado_pago_enabled'=>false,'bank_transfer_enabled'=>false]); $policy=app(PaymentMethodPolicy::class); foreach(['card','mercado_pago','bank_transfer'] as $m){ try{$policy->assertAvailable($outlet,$m);$this->fail($m);}catch(ValidationException){$this->addToAssertionCount(1);} } try{$policy->assertAvailable($outlet,'card','pay');$this->fail('pay card');}catch(ValidationException){$this->addToAssertionCount(1);} }
 public function test_honest_json_errors(): void { $this->getJson('/api/v1/no-existe')->assertStatus(404)->assertJsonPath('success',false)->assertJsonPath('code','http_404'); }
}
