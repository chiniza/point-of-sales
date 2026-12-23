<?php
namespace Tests\Feature\Erp;
use App\Models\MoneyEntry;
use App\Services\ErpClosingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class ErpClosingsIntegrationsCutoverTest extends TestCase { use RefreshDatabase;
 public function test_periods_and_commission_dates(): void { $s=app(ErpClosingService::class);
  [$a,$b]=$s->periodFor('fortnight','2026-12-10'); $this->assertSame(['2026-12-01','2026-12-15'],[$a->toDateString(),$b->toDateString()]);
  [$a,$b]=$s->periodFor('fortnight','2026-12-20'); $this->assertSame(['2026-12-16','2026-12-31'],[$a->toDateString(),$b->toDateString()]);
  $this->assertSame('2026-12-22',$s->commissionPayDate('2026-12-10'));
  $this->assertSame('2027-01-07',$s->commissionPayDate('2026-12-20')); }
 public function test_close_snapshot_hash_blocks_posting_and_reopen_needs_reason(): void { $s=app(ErpClosingService::class);
  MoneyEntry::create(['idempotency_key'=>'m1','account_type'=>'cash','document_type'=>'sale','amount_cents'=>11600,'document_date'=>'2026-12-23','posting_date'=>'2026-12-23']);
  $c=$s->close('day','2026-12-23',1); $this->assertSame(11600,$c->snapshot['balance_cents']); $this->assertSame(64,strlen($c->snapshot_hash));
  try { $s->assertPostingOpen('2026-12-23'); $this->fail('debió bloquear'); } catch (ValidationException $e) { $this->assertArrayHasKey('posting_date',$e->errors()); }
  try { $s->reopen($c->id,1,''); $this->fail('debió exigir motivo'); } catch (ValidationException $e) { $this->assertArrayHasKey('reason',$e->errors()); }
  $s->reopen($c->id,1,'corrección auditada'); $s->assertPostingOpen('2026-12-23'); $this->assertTrue(true); }
 public function test_overdue_exception_blocks_close_and_no_self_resolve(): void { $s=app(ErpClosingService::class);
  $e=$s->openException(['kind'=>'cash','created_by'=>1,'owner_id'=>2,'amount_cents'=>-500,'due_at'=>now()->subHour()]);
  try { $s->resolveException($e->id,1,'yo'); $this->fail('auto-resolver'); } catch (ValidationException $ex) { $this->assertArrayHasKey('resolved_by',$ex->errors()); }
  try { $s->close('day',today()->toDateString(),2); $this->fail('cierre con vencida'); } catch (ValidationException $ex) { $this->assertArrayHasKey('exceptions',$ex->errors()); }
  $s->resolveException($e->id,2,'contado y firmado'); $this->assertSame('resolved',$e->fresh()->status); }
 public function test_integrations_idempotent_anti_echo_no_cost(): void { $s=app(ErpClosingService::class);
  $a=$s->ingestExternal('prestashop','order-1','sale',['total_cents'=>11600]); $b=$s->ingestExternal('prestashop','order-1','sale',['total_cents'=>11600]);
  $this->assertSame($a->id,$b->id);
  try { $s->ingestExternal('prestashop','order-1','sale',['total_cents'=>1]); $this->fail('conflicto'); } catch (ValidationException $e) { $this->assertArrayHasKey('external_id',$e->errors()); }
  $o=$s->enqueueOutbox('msapi','period.closed','msapi-close-1',['hash'=>'abc']); $this->assertSame($o->id,$s->enqueueOutbox('msapi','period.closed','msapi-close-1',['hash'=>'abc'])->id);
  try { $s->enqueueOutbox('mercadopago','settlement','mp-1',['cost_cents'=>1]); $this->fail('costo'); } catch (ValidationException $e) { $this->assertArrayHasKey('payload',$e->errors()); } }
 public function test_opening_balance_two_people_immutable(): void { $s=app(ErpClosingService::class);
  try { $s->openingBalance(['kind'=>'cash','as_of'=>'2026-12-23','amount_cents'=>10000,'prepared_by'=>1,'signed_by'=>1]); $this->fail('dos personas'); }
  catch (ValidationException $e) { $this->assertArrayHasKey('signed_by',$e->errors()); }
  $o=$s->openingBalance(['kind'=>'cash','as_of'=>'2026-12-23','amount_cents'=>10000,'prepared_by'=>1,'signed_by'=>2]);
  $this->expectException(\LogicException::class); $o->update(['amount_cents'=>1]); }
 public function test_ui_budgets(): void { $this->assertSame('modern',config('erp_ui.single_theme')); $this->assertSame(5120,config('erp_ui.performance.pos_cart_delta_max_bytes')); $this->assertSame(44,config('erp_ui.accessibility.min_target_px')); }
}
