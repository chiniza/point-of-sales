<?php
namespace Tests\Feature\Erp;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\BackupService;
use App\Services\FinancialReportService;
use App\Services\ImageUploadService;
use App\Services\MoneyLedgerService;
use App\Services\PrintJobService;
use App\Services\SafeUrlService;
use App\Services\StockReservationService;
use App\Services\WhatsAppConsentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
class ErpNextBlockTest extends TestCase {
 use RefreshDatabase;
 private function fixture(): array {
  $cat=Category::create(['name'=>'Cat','description'=>'','image'=>'']);
  $vh=Warehouse::create(['code'=>'VHA','name'=>'Vista Hermosa','type'=>'branch','is_active'=>true,'sort_order'=>1]);
  $co=Warehouse::create(['code'=>'COA','name'=>'Contry','type'=>'branch','is_active'=>true,'sort_order'=>2]);
  $p=Product::create(['title'=>'Silla','barcode'=>'E2E-1','sku'=>'E2E-1','image'=>'','description'=>'','buy_price'=>600,'sell_price'=>1160,'stock'=>2,'category_id'=>$cat->id,'tax_rate'=>16]);
  $vh->products()->attach($p->id,['stock'=>2]);
  $c=Customer::create(['name'=>'Ana','no_telp'=>'8112345678','address'=>'X']);
  return [$vh,$co,$p,$c];
 }
 public function test_layaway_and_cross_branch_reserve_real_available(): void {
  [$vh,$co,$p,$c]=$this->fixture(); $s=app(StockReservationService::class);
  $a=$s->reserve(['kind'=>'layaway','customer_id'=>$c->id,'product_id'=>$p->id,'source_warehouse_id'=>$vh->id,'qty'=>1,'total_cents'=>116000,'advance_cents'=>20000,'expires_at'=>now()->addDays(7)]);
  $this->assertStringStartsWith('APA-',$a->folio); $this->assertSame(1,$s->available($p->id,$vh->id));
  $b=$s->reserve(['kind'=>'cross_branch','customer_id'=>$c->id,'product_id'=>$p->id,'source_warehouse_id'=>$vh->id,'selling_warehouse_id'=>$co->id,'qty'=>1,'total_cents'=>116000]);
  $this->assertStringStartsWith('VCX-',$b->folio); $this->assertSame(0,$s->available($p->id,$vh->id));
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  $s->reserve(['kind'=>'cross_branch','product_id'=>$p->id,'source_warehouse_id'=>$vh->id,'selling_warehouse_id'=>$co->id,'qty'=>1]);
 }
 public function test_whatsapp_optin_by_purpose_and_revoke(): void {
  [,,,$c]=$this->fixture(); $s=app(WhatsAppConsentService::class);
  $this->assertFalse($s->allows($c->id,'promos'));
  $s->set($c->id,'promos',true); $this->assertTrue($s->allows($c->id,'promos'));
  $this->assertFalse($s->allows($c->id,'collections'));
  $s->set($c->id,'promos',false); $this->assertFalse($s->allows($c->id,'promos'));
 }
 public function test_print_job_idempotent_copy_no_drawer(): void {
  $s=app(PrintJobService::class);
  $a=$s->enqueue('sale-1-original','sale',1); $b=$s->enqueue('sale-1-original','sale',1);
  $this->assertSame($a->id,$b->id); $this->assertSame(1,(int)$a->open_drawer);
  $copy=$s->enqueue('sale-1-copy-1','sale',1,copy:true);
  $this->assertSame('copy',$copy->kind); $this->assertSame(0,(int)$copy->open_drawer);
  $s->markPrinted($a->id); $this->assertDatabaseHas('print_jobs',['id'=>$a->id,'status'=>'printed']);
 }
 public function test_pl_and_treasury_from_ledger_cents(): void {
  $m=app(MoneyLedgerService::class);
  $m->record(['idempotency_key'=>'s1','account_type'=>'cash','document_type'=>'sale','document_id'=>1,'amount_cents'=>11600]);
  $m->record(['idempotency_key'=>'c1','account_type'=>'inventory','document_type'=>'cogs','document_id'=>1,'amount_cents'=>-6000]);
  $m->record(['idempotency_key'=>'e1','account_type'=>'bank','document_type'=>'expense','document_id'=>1,'amount_cents'=>-1000]);
  $m->record(['idempotency_key'=>'d1','account_type'=>'rental_deposit_liability','document_type'=>'rental_deposit','document_id'=>1,'amount_cents'=>50000]);
  $f=app(FinancialReportService::class);
  $pl=$f->profitAndLoss(now()->startOfMonth(),now()->endOfMonth());
  $this->assertSame(5600,$pl['gross_profit_cents']); $this->assertSame(4600,$pl['net_profit_cents']);
  $t=$f->treasury(); $this->assertSame(11600,$t['cash_cents']); $this->assertSame(50000,$t['liabilities_cents']);
 }
 public function test_backup_hash_verify_and_public_disk_rejected(): void {
  Storage::fake('local'); $this->fixture();
  $b=app(BackupService::class); $r=$b->create('local');
  $this->assertTrue($b->verify('local',$r['path'],$r['sha256']));
  $this->assertFalse($b->verify('local',$r['path'],str_repeat('0',64)));
  $this->expectException(\DomainException::class); $b->create('public');
 }
 public function test_safe_url_and_upload_fail_closed(): void {
  $s=app(SafeUrlService::class);
  $this->assertFalse($s->isPublicHttpUrl('http://127.0.0.1/admin'));
  $this->assertFalse($s->isPublicHttpUrl('http://10.0.0.5/x'));
  $this->assertFalse($s->isPublicHttpUrl('https://user:pass@example.com/x'));
  $this->assertFalse($s->isPublicHttpUrl('file:///etc/passwd'));
  $this->assertTrue($s->isPublicHttpUrl('https://8.8.8.8/image.png'));
  $file=UploadedFile::fake()->createWithContent('evil.html','<script>alert(1)</script>');
  $this->expectException(\DomainException::class);
  app(ImageUploadService::class)->store($file,'products');
 }
}
