<?php

namespace Tests\Feature\Quotations;

use App\Models\Cart;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Outlet;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuotationFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->firstOrFail();
        $this->admin->markEmailAsVerified();
        $category = Category::create(['name' => 'Equipo', 'description' => 'x', 'image' => 'c.png']);
        $this->product = Product::create([
            'category_id' => $category->id, 'image' => 'p.png', 'barcode' => 'BRCD-QF1',
            'title' => 'Silla de ruedas', 'description' => 'x', 'buy_price' => 500,
            'sell_price' => 1160, 'stock' => 20, 'tax_rate' => 16, 'is_active' => true,
        ]);
        $this->warehouse = Warehouse::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->warehouse->products()->attach($this->product->id, ['stock' => 20]);
        CashierShift::create([
            'user_id' => $this->admin->id, 'opened_by' => $this->admin->id,
            'warehouse_id' => $this->warehouse->id, 'opened_at' => now(),
            'opening_cash' => 500, 'expected_cash' => 500, 'status' => 'open',
        ]);
    }

    private function makeQuotation(array $overrides = [], array $items = [['qty' => 1]]): Quotation
    {
        $this->actingAs($this->admin)->post(route('quotations.store'), array_merge([
            'valid_until' => now()->addDays(15)->toDateString(),
            'items' => collect($items)->map(fn ($i) => array_merge(
                ['product_id' => $this->product->id],
                $i,
            ))->all(),
        ], $overrides))->assertRedirect()->assertSessionHasNoErrors();

        return Quotation::latest('id')->firstOrFail();
    }

    public function test_vigencia_hoy_sigue_valida_y_ayer_ya_vencio(): void
    {
        $hoy = $this->makeQuotation(['valid_until' => today()->toDateString()]);
        $this->assertSame('borrador', $hoy->effective_status);

        $ayer = Quotation::create([
            'folio' => 'COT-TEST-AYER', 'status' => 'enviada',
            'valid_until' => today()->subDay(), 'total' => 1160,
            'warehouse_id' => $this->warehouse->id,
        ]);
        $this->assertSame('vencida', $ayer->effective_status);
        $this->assertSame([$ayer->id], Quotation::effectiveStatus('vencida')->pluck('id')->all());
        $this->assertSame([$hoy->id], Quotation::effectiveStatus('borrador')->pluck('id')->all());

        // Una vencida no se puede convertir a venta.
        $ayer->items()->create([
            'product_id' => $this->product->id, 'description' => $this->product->title,
            'qty' => 1, 'unit_price' => 1160, 'tax_rate' => 16, 'line_total' => 1160,
        ]);
        $this->actingAs($this->admin)->from(route('quotations.index'))
            ->post(route('quotations.convert', $ayer->id))
            ->assertSessionHasErrors('status');
    }

    public function test_no_se_puede_crear_ya_vencida_ni_con_descuento_mayor_al_total(): void
    {
        $this->actingAs($this->admin)->from(route('quotations.index'))->post(route('quotations.store'), [
            'valid_until' => today()->subDay()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertSessionHasErrors('valid_until');

        $this->actingAs($this->admin)->from(route('quotations.index'))->post(route('quotations.store'), [
            'discount' => 99999,
            'items' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertSessionHasErrors('discount');

        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_folio_no_se_repite_al_borrar(): void
    {
        $a = $this->makeQuotation();
        $b = $this->makeQuotation();
        $this->assertNotSame($a->folio, $b->folio);

        $this->actingAs($this->admin)->delete(route('quotations.destroy', $b->id))->assertRedirect();
        $c = $this->makeQuotation();
        $this->assertNotSame($a->folio, $c->folio);
        $this->assertNotSame($b->folio, $c->folio);
    }

    public function test_lista_de_precios_del_cliente_y_partidas_repetidas(): void
    {
        $lista = PriceList::firstOrCreate(['slug' => 'mayoreo'], ['name' => 'Mayoreo', 'is_active' => true]);
        PriceListItem::create(['price_list_id' => $lista->id, 'product_id' => $this->product->id, 'price' => 928]);
        $customer = Customer::create([
            'name' => 'Mayoreo SA', 'no_telp' => '8112345678', 'address' => 'Monterrey',
            'rfc' => 'ABC010101AAA', 'price_list_id' => $lista->id,
        ]);

        $q = $this->makeQuotation(
            ['customer_id' => $customer->id],
            [['qty' => 2], ['qty' => 3]],
        );

        $this->assertSame($lista->id, (int) $q->price_list_id);
        $this->assertSame(928 * 5, (int) $q->total);
        $this->assertCount(1, $q->items);
        $this->assertSame(5, (int) $q->items->first()->qty);
    }

    public function test_estados_solo_transiciones_validas(): void
    {
        $q = $this->makeQuotation();

        // vencida/convertida no se ponen a mano.
        foreach (['vencida', 'convertida'] as $status) {
            $this->actingAs($this->admin)->from(route('quotations.index'))
                ->patch(route('quotations.status', $q->id), ['status' => $status])
                ->assertSessionHasErrors('status');
        }
        $this->assertSame('borrador', $q->fresh()->status);

        $this->actingAs($this->admin)->patch(route('quotations.status', $q->id), ['status' => 'enviada'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->patch(route('quotations.status', $q->id), ['status' => 'aceptada'])
            ->assertRedirect()->assertSessionHasNoErrors();
        // aceptada no regresa a borrador.
        $this->actingAs($this->admin)->from(route('quotations.index'))
            ->patch(route('quotations.status', $q->id), ['status' => 'borrador'])
            ->assertSessionHasErrors('status');
        $this->assertSame('aceptada', $q->fresh()->status);
    }

    public function test_editar_recalcula_y_reactiva_vencida(): void
    {
        $q = $this->makeQuotation(['discount' => 160]);
        $this->assertSame(1000, (int) $q->total);

        $q->update(['valid_until' => today()->subDay()]);
        $this->assertSame('vencida', $q->fresh()->effective_status);

        $this->actingAs($this->admin)->put(route('quotations.update', $q->id), [
            'valid_until' => today()->addDays(10)->toDateString(),
            'discount' => 0,
            'items' => [['product_id' => $this->product->id, 'qty' => 2, 'unit_price' => 1000]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $q->refresh();
        $this->assertSame('borrador', $q->effective_status);
        $this->assertSame(2000, (int) $q->total);
        $this->assertSame(2, (int) $q->items->first()->qty);
    }

    public function test_cotizar_desde_pos_respeta_precio_y_descuento_del_carrito(): void
    {
        $lista = PriceList::firstOrCreate(['slug' => 'mayoreo'], ['name' => 'Mayoreo', 'is_active' => true]);
        PriceListItem::create(['price_list_id' => $lista->id, 'product_id' => $this->product->id, 'price' => 928]);
        $customer = Customer::create([
            'name' => 'Mayoreo SA', 'no_telp' => '8112345678', 'address' => 'Monterrey',
            'rfc' => 'ABC010101AAB', 'price_list_id' => $lista->id,
        ]);
        Cart::create([
            'cashier_id' => $this->admin->id, 'warehouse_id' => $this->warehouse->id,
            'product_id' => $this->product->id, 'qty' => 2, 'price' => 2320,
        ]);

        $this->actingAs($this->admin)->post(route('quotations.from-cart'), [
            'customer_id' => $customer->id, 'discount' => 56, 'note' => 'Entrega en sucursal',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $q = Quotation::firstOrFail();
        $this->assertSame(928, (int) $q->items->first()->unit_price);
        $this->assertSame(928 * 2 - 56, (int) $q->total);
        $this->assertSame('Entrega en sucursal', $q->note);
        $this->assertSame($this->warehouse->id, (int) $q->warehouse_id);
    }

    public function test_convertir_cobra_precio_cotizado_aunque_cambie_la_lista(): void
    {
        $customer = Customer::create([
            'name' => 'Cliente', 'no_telp' => '8112345678', 'address' => 'Monterrey',
            'rfc' => 'ABC010101AAC',
        ]);
        // Precio especial cotizado a mano + descuento.
        $q = $this->makeQuotation(
            ['customer_id' => $customer->id, 'discount' => 100],
            [['qty' => 2, 'unit_price' => 1000]],
        );
        $this->assertSame(1900, (int) $q->total);

        // El precio de lista sube después de cotizar.
        $this->product->update(['sell_price' => 2000]);

        $this->actingAs($this->admin)->post(route('quotations.convert', $q->id))
            ->assertRedirect(route('transactions.index', [
                'customer_id' => $customer->id, 'discount' => 100, 'quotation' => $q->folio,
            ]));
        $this->assertSame('borrador', $q->fresh()->status);

        $this->actingAs($this->admin)->from(route('transactions.index'))->post(route('transactions.store'), [
            'customer_id' => $customer->id, 'cash' => 1900, 'discount' => 100, 'grand_total' => 1900,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $transaction = Transaction::firstOrFail();
        $this->assertSame(1900, (int) $transaction->grand_total);
        $q->refresh();
        $this->assertSame('convertida', $q->status);
        $this->assertSame($transaction->id, (int) $q->converted_transaction_id);

        // Convertida ya no se edita, borra ni reconvierte.
        $this->actingAs($this->admin)->from(route('quotations.index'))
            ->put(route('quotations.update', $q->id), [
                'items' => [['product_id' => $this->product->id, 'qty' => 1]],
            ])->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->from(route('quotations.index'))
            ->delete(route('quotations.destroy', $q->id))->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->from(route('quotations.index'))
            ->post(route('quotations.convert', $q->id))->assertSessionHasErrors('status');
    }

    public function test_busqueda_y_estado_no_se_filtran_entre_si(): void
    {
        $customer = Customer::create([
            'name' => 'Buscable SA', 'no_telp' => '8112345678', 'address' => 'Monterrey',
            'rfc' => 'ABC010101AAD',
        ]);
        $aceptada = $this->makeQuotation(['customer_id' => $customer->id]);
        $aceptada->update(['status' => 'aceptada']);
        $borrador = $this->makeQuotation(['customer_id' => $customer->id]);

        $response = $this->actingAs($this->admin)
            ->get(route('quotations.index', ['search' => 'Buscable', 'status' => 'borrador']));
        $response->assertOk();
        $folios = collect($response->viewData('page')['props']['quotations']['data'])->pluck('folio');
        $this->assertSame([$borrador->folio], $folios->all());
    }

    public function test_otra_sucursal_no_ve_ni_descarga_la_cotizacion(): void
    {
        $outletA = Outlet::create(['code' => 'VH', 'name' => 'Vista Hermosa', 'is_active' => true, 'is_sales_enabled' => true]);
        $outletB = Outlet::create(['code' => 'CT', 'name' => 'Contry', 'is_active' => true, 'is_sales_enabled' => true]);
        $this->warehouse->update(['outlet_id' => $outletA->id]);
        $warehouseB = Warehouse::create([
            'code' => 'CT', 'name' => 'Contry', 'type' => 'branch', 'is_active' => true,
            'sort_order' => 1, 'outlet_id' => $outletB->id,
        ]);

        $q = $this->makeQuotation();
        $q->update(['warehouse_id' => $warehouseB->id]);

        $cashier = User::where('email', 'cashier@gmail.com')->firstOrFail();
        $cashier->markEmailAsVerified();
        $cashier->outlets()->attach($outletA->id);

        $response = $this->actingAs($cashier)->get(route('quotations.index'));
        $response->assertOk();
        $folios = collect($response->viewData('page')['props']['quotations']['data'])->pluck('folio');
        $this->assertNotContains($q->folio, $folios);

        $this->actingAs($cashier)->get(route('quotations.pdf', $q->id))->assertNotFound();
        $this->actingAs($cashier)->delete(route('quotations.destroy', $q->id))->assertNotFound();
    }

    public function test_pdf_se_genera(): void
    {
        $q = $this->makeQuotation(['discount' => 60]);
        $response = $this->actingAs($this->admin)->get(route('quotations.pdf', $q->id));
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
    }

    public function test_sin_permiso_no_accede(): void
    {
        $user = User::create([
            'name' => 'Sin Permisos', 'email' => 'sinpermisos@example.com', 'password' => 'password',
        ]);
        $user->markEmailAsVerified();
        $this->actingAs($user)->get(route('quotations.index'))->assertForbidden();
        $this->actingAs($user)->post(route('quotations.store'), [
            'items' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertForbidden();
    }
}
