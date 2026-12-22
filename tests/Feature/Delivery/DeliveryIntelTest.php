<?php
namespace Tests\Feature\Delivery;
use App\Http\Requests\Pos\CheckoutRequest;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;
class DeliveryIntelTest extends TestCase
{
    use RefreshDatabase;
    public function test_delivery_requires_recipient_and_parcel_requires_state_cp(): void
    {
        $rules = (new CheckoutRequest)->rules();
        $this->assertTrue(Validator::make(['order_type'=>'delivery','delivery_type'=>'local'], $rules)->fails());
        $local = ['order_type'=>'delivery','delivery_type'=>'local','recipient_name'=>'Ana','recipient_phone'=>'81','delivery_street'=>'Canadá 206','delivery_colonia'=>'Vista Hermosa','delivery_municipio'=>'Monterrey'];
        $this->assertTrue(Validator::make($local, $rules)->passes());
        $parcel = array_merge($local, ['delivery_type'=>'parcel']);
        $this->assertTrue(Validator::make($parcel, $rules)->fails()); // falta estado/CP, guía no indispensable
        $parcel += ['delivery_estado'=>'Nuevo León','delivery_cp'=>'64620'];
        $this->assertTrue(Validator::make($parcel, $rules)->passes());
    }
    public function test_tracking_can_be_added_after_sale(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $admin = User::where('email','arya@gmail.com')->firstOrFail(); $admin->markEmailAsVerified();
        $wh = Warehouse::create(['code'=>'VH','name'=>'Vista Hermosa','type'=>'branch','is_active'=>true,'sort_order'=>0]);
        $sale = Transaction::create(['cashier_id'=>$admin->id,'warehouse_id'=>$wh->id,'invoice'=>'INV-ENV-1','cash'=>100,'change'=>0,'discount'=>0,'grand_total'=>100,'payment_method'=>'cash','payment_status'=>'paid','order_type'=>'delivery','delivery_type'=>'parcel','delivery_municipio'=>'Guadalupe','delivery_colonia'=>'Centro','delivery_estado'=>'Nuevo León','delivery_shipping_cost'=>150,'shipping_cost'=>150,'shipping_included_in_total'=>true]);
        $this->actingAs($admin)->patch(route('transactions.delivery.update',$sale->id),['courier'=>'Estafeta','tracking_number'=>'123456'])->assertRedirect();
        $this->assertSame('123456', $sale->fresh()->tracking_number);
    }
}
