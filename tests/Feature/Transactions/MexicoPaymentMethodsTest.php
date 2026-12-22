<?php

namespace Tests\Feature\Transactions;

use App\Models\PaymentSetting;
use App\Models\TransactionTender;
use App\Services\TransactionTenderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MexicoPaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_mexico_methods_are_offered(): void
    {
        $setting = PaymentSetting::create(['default_gateway' => 'cash']);
        $values = array_column($setting->enabledGateways(), 'value');
        $this->assertSame(['cash', 'card', 'mercado_pago'], $values);
    }

    public function test_card_and_mercado_pago_tenders_are_paid_and_indonesian_rejected(): void
    {
        $service = new TransactionTenderService(new PaymentSetting);
        $tenders = $service->normalize([
            ['method' => 'card', 'amount' => 600],
            ['method' => 'mercado_pago', 'amount' => 400],
        ], 1000);
        $this->assertSame([TransactionTender::STATUS_PAID, TransactionTender::STATUS_PAID], array_column($tenders, 'payment_status'));

        foreach (['midtrans', 'xendit', 'qris'] as $legacy) {
            try {
                $service->normalize([['method' => $legacy, 'amount' => 1000]], 1000);
                $this->fail("{$legacy} debió rechazarse");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
