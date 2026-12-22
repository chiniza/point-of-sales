<?php
namespace Tests\Feature\Reports;
use App\Models\Customer; use App\Models\User; use App\Models\Transaction; use App\Queries\Reports\SalesInsightsQuery;
use Illuminate\Foundation\Testing\RefreshDatabase; use Tests\TestCase;
class VentaPublicoMetricsTest extends TestCase {
 use RefreshDatabase;
 public function test_venta_publico_not_repeat_customer(): void {
  $publico = Customer::create(['name'=>'Venta a Público','rfc'=>'XAXX010101000']);
  $real = Customer::create(['name'=>'Cliente Real','rfc'=>'ABC010101ABC']);
  foreach ([$publico,$publico,$publico,$real,$real] as $i=>$c) {
    Transaction::create(['cashier_id'=>User::factory()->create()->id,'invoice'=>'T-'.$i,'customer_id'=>$c->id,'grand_total'=>100,'cash'=>100,'change'=>0,'discount'=>0,'payment_method'=>'cash','payment_status'=>'paid']);
  }
  $m = app(SalesInsightsQuery::class)->repeatCustomerMetrics(['warehouse_ids'=>[],'include_legacy'=>true]);
  $this->assertSame(1, $m['summary']['active_customers']);
  $this->assertSame(1, $m['summary']['repeat_customers']);
  $this->assertSame('Cliente Real', $m['top_customers'][0]['customer_name']);
 }
}
