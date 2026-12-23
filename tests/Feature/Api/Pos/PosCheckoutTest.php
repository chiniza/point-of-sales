<?php

namespace Tests\Feature\Api\Pos;

use App\Models\Setting;
use App\Models\Transaction;

class PosCheckoutTest extends PosApiTestCase
{
    public function test_checkout_returns_expected_transaction_shape(): void
    {
        $this->openShift();
        $this->addProductToCart(2);

        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => 'cash',
            'cash' => 50000,
        ])->assertCreated()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'id',
                    'invoice',
                    'subtotal',
                    'discount',
                    'shipping_cost',
                    'tax_rate',
                    'tax_total',
                    'grand_total',
                    'cash',
                    'change',
                    'payment_method',
                    'payment_status',
                    'created_at',
                ],
            ])
            ->assertJsonPath('data.payment_method', 'cash')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.grand_total', 20000)
            ->assertJsonPath('data.change', 30000);

        $this->assertDatabaseCount('carts', 0);
        $this->assertDatabaseHas('products', [
            'id' => $this->product->id,
            'stock' => 48,
        ]);
    }

    public function test_discount_exactly_at_cap_is_not_remarked_pending_approval_after_charging(): void
    {
        // Tope por monto $1,000: el servicio permite descuento == tope
        // (rechaza solo > tope). El trait no debe re-marcar la venta ya
        // cobrada como pending_approval con el umbral >= del modelo.
        Setting::set('discount_approval_threshold', '1000');
        Setting::set('discount_approval_percent_threshold', '0');

        $this->openShift();
        $this->addProductToCart(2); // 2 x $10,000

        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => 'cash',
            'cash' => 50000,
            'discount' => 1000,
            'discount_reason' => 'Precio acordado',
        ])->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.discount', 1000)
            ->assertJsonPath('data.grand_total', 19000);

        $transaction = Transaction::firstOrFail();
        $this->assertSame('paid', $transaction->payment_status->value ?? $transaction->payment_status);
        $this->assertNull($transaction->discount_approval_status);
        $this->assertDatabaseCount('discount_approval_logs', 0);
        $this->assertSame('Precio acordado', $transaction->discount_reason);
    }

    public function test_discount_without_reason_is_rejected(): void
    {
        $this->openShift();
        $this->addProductToCart(1);

        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => 'cash',
            'cash' => 50000,
            'discount' => 500,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('discount_reason');

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_discount_reaching_zero_total_is_rejected(): void
    {
        $this->openShift();
        $this->addProductToCart(1); // subtotal $10,000

        $this->postJson('/api/v1/pos/checkout', [
            'payment_method' => 'cash',
            'cash' => 0,
            'discount' => 10000,
            'discount_reason' => 'Regalo',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('discount');

        $this->assertDatabaseCount('transactions', 0);
    }
}
