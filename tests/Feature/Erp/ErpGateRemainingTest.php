<?php
namespace Tests\Feature\Erp;
use App\Imports\ProductsImport;
use App\Models\Category;
use App\Models\CfdiInvoice;
use App\Models\MoneyEntry;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\BackupService;
use App\Services\Cfdi\Pac\FakePacDriver;
use App\Services\Cfdi\Pac\SimulatedPacDriver;
use App\Services\FinancialReportService;
use App\Services\MoneyLedgerService;
use App\Services\NetworkPrintService;
use App\Services\PrintJobService;
use App\Services\TransactionTenderService;
use App\Support\Checkout\CheckoutFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;
class ErpGateRemainingTest extends TestCase {
 use RefreshDatabase;
 public function test_escpos_bytes_copy_never_drawer_and_accent_cp850(): void {
  $s=app(NetworkPrintService::class);
  $orig=$s->payload("Collarín ñ\nTOTAL 116",['open_drawer'=>true]);
  $this->assertStringStartsWith("\x1b@\x1bt\x02",$orig);
  $this->assertStringContainsString("\x1bp\x00\x19\xfa",$orig);
  $this->assertStringEndsWith("\x1dV B\x00",$orig);
  $this->assertStringNotContainsString('\\x00',$orig);
  $copy=$s->payload('TOTAL 116',['copy'=>true,'open_drawer'=>true]);
  $this->assertStringContainsString('*** COPIA ***',$copy);
  $this->assertStringNotContainsString("\x1bp",$copy);
 }
 public function test_print_job_conflict_and_printed_idempotent(): void {
  $s=app(PrintJobService::class); $a=$s->enqueue('k1','sale',7);
  try{$s->enqueue('k1','sale',8);$this->fail('conflict');}catch(\DomainException){$this->addToAssertionCount(1);}
  $s->markPrinted($a->id); $s->markPrinted($a->id); $s->markFailed($a->id,'tarde');
  $this->assertDatabaseHas('print_jobs',['id'=>$a->id,'status'=>'printed','attempts'=>1]);
 }
 public function test_backup_restore_drill_private_disk(): void {
  Storage::fake('local');
  $cat=Category::create(['name'=>'Cat','description'=>'','image'=>'']);
  $p=Product::create(['title'=>'Silla','barcode'=>'BK-1','sku'=>'BK-1','image'=>'','description'=>'','buy_price'=>10,'sell_price'=>20,'stock'=>3,'category_id'=>$cat->id,'tax_rate'=>0]);
  $b=app(BackupService::class); $r=$b->create('local');
  $p->update(['title'=>'Cambiado','stock'=>0]);
  Product::create(['title'=>'Extra','barcode'=>'BK-2','sku'=>'BK-2','image'=>'','description'=>'','buy_price'=>1,'sell_price'=>2,'stock'=>1,'category_id'=>$cat->id,'tax_rate'=>0]);
  $restored=$b->restore('local',$r['path'],$r['sha256'],force:true);
  $this->assertSame(1,$restored['products']);
  $this->assertDatabaseHas('products',['barcode'=>'BK-1','title'=>'Silla','stock'=>3]);
  $this->assertDatabaseMissing('products',['barcode'=>'BK-2']);
  $this->assertFalse($b->verify('local','../secret.json',$r['sha256']));
 }
 public function test_import_dry_run_writes_nothing_and_reports_diff(): void {
  Warehouse::create(['code'=>'VH','name'=>'Vista Hermosa','type'=>'main','is_active'=>true]);
  $cat=Category::create(['name'=>'Auxiliares','description'=>'','image'=>'']);
  Product::create(['title'=>'Andadera','barcode'=>'A-1','sku'=>'A-1','image'=>'','description'=>'','buy_price'=>0,'sell_price'=>599,'stock'=>12,'category_id'=>$cat->id,'tax_rate'=>16]);
  $csv=tempnam(sys_get_temp_dir(),'dry').'.csv';
  file_put_contents($csv,implode("\n",[
   'codigo_barras,sku,nombre,categoria,precio_compra,precio_venta,existencia,tasa_iva',
   'A-1,A-1,Andadera,Auxiliares,0,649,10,16',
   'A-2,A-2,Nueva,Auxiliares,0,100,1,16',
   'A-3,A-1,Duplicada,Auxiliares,0,100,1,16',
  ]));
  $import=new ProductsImport(dryRun:true); Excel::import($import,$csv);
  $this->assertSame(1,Product::count());
  $this->assertSame(599,(int)Product::where('barcode','A-1')->value('sell_price'));
  $this->assertSame(['update','create','error'],array_column($import->getPreview(),'action'));
  $this->assertCount(1,$import->getErrors());
 }
 public function test_manual_reference_tender_and_reconciliation(): void {
  $outlet=Outlet::create(['code'=>'VH','name'=>'Vista Hermosa','is_active'=>true,'is_sales_enabled'=>true]);
  PaymentSetting::create(['outlet_id'=>$outlet->id,'default_gateway'=>'cash','cash_enabled'=>true,'card_enabled'=>true,'mercado_pago_enabled'=>true,'bank_transfer_enabled'=>true]);
  $rows=app(TransactionTenderService::class)->normalize([
   ['method'=>'cash','amount'=>50,'cash_received'=>50],
   ['method'=>'mercado_pago','amount'=>66,'payment_reference'=>'MP-123'],
  ],116,false,$outlet);
  $this->assertSame('MP-123',$rows[1]['payment_reference']);
  $m=app(MoneyLedgerService::class);
  $m->record(['idempotency_key'=>'sale:9:2','account_type'=>'mercado_pago','document_type'=>'sale','document_id'=>9,'amount_cents'=>6600,'method'=>'mercado_pago','reference'=>'MP-123']);
  $m->record(['idempotency_key'=>'sale:10:1','account_type'=>'terminal','document_type'=>'sale','document_id'=>10,'amount_cents'=>10000,'method'=>'card','reference'=>'AUTH-9']);
  $rec=app(FinancialReportService::class)->reconcileReferences([
   ['method'=>'mercado_pago','reference'=>'mp-123','amount_cents'=>6600],
   ['method'=>'card','reference'=>'AUTH-X','amount_cents'=>10000],
  ]);
  $this->assertCount(1,$rec['matched']); $this->assertCount(1,$rec['missing_in_ledger']);
  $this->assertCount(1,$rec['unexpected_in_ledger']); $this->assertFalse($rec['balanced']);
  $this->assertSame(6600,app(FinancialReportService::class)->treasury()['mercado_pago_cents']);
 }
 public function test_offline_fingerprint_includes_reference(): void {
  $base=['items'=>[['product_id'=>1,'qty'=>1]],'payment_method'=>'split','tenders'=>[['method'=>'card','amount'=>100,'payment_reference'=>'A-1']]];
  $changed=$base; $changed['tenders'][0]['payment_reference']='A-2';
  $this->assertNotSame(CheckoutFingerprint::fromSyncPayload($base),CheckoutFingerprint::fromSyncPayload($changed));
  $this->assertSame(CheckoutFingerprint::fromSyncPayload($base),CheckoutFingerprint::fromSyncPayload($base));
 }
 public function test_fake_pac_contract_gated_and_simulated_no_uuid(): void {
  config(['cfdi.pac.fake.enabled'=>true]);
  $invoice=new CfdiInvoice(); $invoice->id=42;
  $fake=(new FakePacDriver)->stamp($invoice,'<xml/>');
  $this->assertSame('timbrada',$fake['status']); $this->assertTrue($fake['response']['fake']);
  $this->assertMatchesRegularExpression('/^[0-9A-F-]{36}$/',$fake['uuid']);
  $this->assertSame($fake['uuid'],(new FakePacDriver)->stamp($invoice,'<xml/>')['uuid']);
  $cancel=(new FakePacDriver)->cancel($invoice,'02',null);
  $this->assertSame('cancelada',$cancel['status']);
  config(['cfdi.pac.fake.enabled'=>false]);
  $this->assertSame('error',(new FakePacDriver)->stamp($invoice,'<xml/>')['status']);
  $sim=(new SimulatedPacDriver)->stamp($invoice,'<xml/>');
  $this->assertSame('pendiente_timbrar',$sim['status']); $this->assertNull($sim['uuid']);
 }
}
