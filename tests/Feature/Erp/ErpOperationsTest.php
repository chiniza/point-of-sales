<?php
namespace Tests\Feature\Erp;
use App\Models\{MoneyEntry,Payable,Category,Product,StockOpname,StockOpnameItem};
use App\Services\ErpOperationsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class ErpOperationsTest extends TestCase { use RefreshDatabase;
 public function test_fiscal_cascade_and_three_way(): void { $s=app(ErpOperationsService::class);
  $this->assertArrayHasKey('regimen_fiscal',$s->fiscalErrors(['tipo_persona'=>'M','rfc'=>'ABC010101AAA','regimen_fiscal'=>'612','uso_cfdi'=>'G03']));
  $this->assertArrayHasKey('uso_cfdi',$s->fiscalErrors(['tipo_persona'=>'F','rfc'=>'ABCD010101AAA','regimen_fiscal'=>'616','uso_cfdi'=>'G03']));
  $p=Payable::create(['document_number'=>'ENT-1','total'=>116,'paid'=>50,'status'=>'partial']);
  $this->assertSame('variance',$s->threeWayMatch($p,'123e4567-e89b-12d3-a456-426614174000',10000,1));
  $this->assertSame('matched',$s->threeWayMatch($p,'123e4567-e89b-12d3-a456-426614174000',11600,1)); }
 public function test_idempotency_denominations_ledger_report(): void { $s=app(ErpOperationsService::class); $n=0;
  $a=$s->idempotent('x','k',['a'=>1],function()use(&$n){$n++;return ['ok'=>1];}); $b=$s->idempotent('x','k',['a'=>1],function()use(&$n){$n++;return ['ok'=>2];});
  $this->assertSame($a,$b); $this->assertSame(1,$n); $this->assertSame(150050,$s->denominationTotalCents([100000=>1,50000=>1,50=>1]));
  MoneyEntry::create(['idempotency_key'=>'m1','account_type'=>'cash','document_type'=>'sale','amount_cents'=>11600,'document_date'=>today(),'posting_date'=>today()]);
  $this->assertSame(11600,$s->ledgerReport()['balance_cents']); }
 public function test_blind_count_trap_and_no_self_approve(): void { $s=app(ErpOperationsService::class);
  $o=StockOpname::create(['code'=>'OPN-T','status'=>'draft','blind_count'=>true]);
  $cat=Category::create(['name'=>'T','image'=>'','description'=>'']); $prod=Product::create(['category_id'=>$cat->id,'title'=>'Trampa','sell_price'=>1,'buy_price'=>1,'stock'=>0]); StockOpnameItem::create(['stock_opname_id'=>$o->id,'product_id'=>$prod->id,'system_stock'=>0,'physical_stock'=>0,'is_trap'=>true]);
  $this->assertSame([['id'=>$o->items[0]->id,'product_id'=>$prod->id,'physical_stock'=>0]],$s->blindCountPayload($o->fresh('items')));
  $this->expectException(ValidationException::class); $s->validateBlindCount($o,7,7); }
}
