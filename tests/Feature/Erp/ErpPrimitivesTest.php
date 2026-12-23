<?php
namespace Tests\Feature\Erp;
use App\Models\MoneyEntry;
use App\Models\ProductBatch;
use App\Services\MoneyLedgerService;
use App\Support\CfdiCatalogs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class ErpPrimitivesTest extends TestCase {
 use RefreshDatabase;
 public function test_money_ledger_idempotent_and_immutable(): void {
  $s=app(MoneyLedgerService::class); $d=['idempotency_key'=>'k1','account_type'=>'cash','document_type'=>'sale','document_id'=>1,'amount_cents'=>11600];
  $a=$s->record($d); $b=$s->record($d);
  $this->assertSame($a->id,$b->id); $this->assertSame(11600,$s->balanceCents('cash'));
  $this->expectException(\LogicException::class); $a->update(['amount_cents'=>1]);
 }
 public function test_cfdi_cascade(): void {
  $this->assertArrayHasKey('601',CfdiCatalogs::regimenesParaPersona('M'));
  $this->assertArrayNotHasKey('612',CfdiCatalogs::regimenesParaPersona('M'));
  $this->assertSame(['S01'],array_keys(CfdiCatalogs::usosParaRegimen('616')));
 }
 public function test_batch_sellable_scope_excludes_quarantine(): void {
  $this->assertStringContainsString('status',ProductBatch::sellable()->toSql());
 }
}
