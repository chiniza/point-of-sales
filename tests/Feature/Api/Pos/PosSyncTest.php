<?php

namespace Tests\Feature\Api\Pos;

use App\Models\Transaction;

class PosSyncTest extends PosApiTestCase
{
    public function test_sync_returns_expected_result_shape(): void
    {
        $this->openShift();

        $uuid = '550e8400-e29b-41d4-a716-446655440021';

        $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [
                [
                    'client_uuid' => $uuid,
                    'items' => [
                        ['product_id' => $this->product->id, 'qty' => 2],
                    ],
                    'cash' => 50000,
                ],
            ],
        ])->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'results' => [
                        [
                            'client_uuid',
                            'status',
                            'transaction_id',
                            'invoice',
                            'grand_total',
                        ],
                    ],
                ],
            ])
            ->assertJsonPath('data.results.0.client_uuid', $uuid)
            ->assertJsonPath('data.results.0.status', 'synced')
            ->assertJsonPath('data.results.0.grand_total', 20000);
    }

    public function test_sync_splits_offline_tenders_into_split_payment(): void
    {
        $this->openShift();

        $response = $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [
                [
                    'client_uuid' => '550e8400-e29b-41d4-a716-446655440022',
                    'items' => [
                        ['product_id' => $this->product->id, 'qty' => 2],
                    ],
                    'payment_method' => 'split',
                    'tenders' => [
                        ['method' => 'cash', 'amount' => 12000, 'cash_received' => 12000],
                        ['method' => 'cash', 'amount' => 8000],
                    ],
                ],
            ],
        ])->assertOk();

        $uuid = '550e8400-e29b-41d4-a716-446655440022';

        $response->assertJsonPath('data.results.0.status', 'synced')
            ->assertJsonPath('data.results.0.grand_total', 20000);

        $transaction = Transaction::where('client_uuid', $uuid)->firstOrFail();

        $this->assertSame('split', $transaction->payment_method);
        $this->assertSame(20000, $transaction->grand_total);
        $this->assertCount(2, $transaction->tenders);
        // Kolom cash = total uang diterima di seluruh tender cash (12000 + 8000).
        $this->assertSame(20000, $transaction->cash);
        $this->assertSame(0, $transaction->change);
    }

    public function test_sync_duplicate_tender_payload_is_idempotent(): void
    {
        $this->openShift();

        $uuid = '550e8400-e29b-41d4-a716-446655440023';
        $payload = [
            'client_uuid' => $uuid,
            'items' => [
                ['product_id' => $this->product->id, 'qty' => 1],
            ],
            'payment_method' => 'split',
            'tenders' => [
                ['method' => 'cash', 'amount' => 5000, 'cash_received' => 5000],
                ['method' => 'cash', 'amount' => 5000],
            ],
        ];

        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [$payload]])
            ->assertJsonPath('data.results.0.status', 'synced');

        $first = Transaction::where('client_uuid', $uuid)->firstOrFail();

        // Flush kedua dengan payload identik → duplicate, tanpa transaksi baru.
        $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [$payload]])
            ->assertJsonPath('data.results.0.status', 'duplicate');

        $this->assertSame(1, Transaction::where('client_uuid', $uuid)->count());
        $this->assertCount(2, $first->tenders);
    }

    public function test_sync_detects_tender_change_conflict_for_same_uuid(): void
    {
        $this->openShift();

        $uuid = '550e8400-e29b-41d4-a716-446655440024';

        $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [
                [
                    'client_uuid' => $uuid,
                    'items' => [
                        ['product_id' => $this->product->id, 'qty' => 1],
                    ],
                    'payment_method' => 'split',
                    'tenders' => [
                        ['method' => 'cash', 'amount' => 5000],
                        ['method' => 'cash', 'amount' => 5000],
                    ],
                ],
            ],
        ])->assertJsonPath('data.results.0.status', 'synced');

        // UUID sama, tender berbeda → conflict (fingerprint menyertakan tenders).
        $this->postJson('/api/v1/pos/transactions/sync', [
            'transactions' => [
                [
                    'client_uuid' => $uuid,
                    'items' => [
                        ['product_id' => $this->product->id, 'qty' => 1],
                    ],
                    'payment_method' => 'split',
                    'tenders' => [
                        ['method' => 'cash', 'amount' => 7000],
                        ['method' => 'cash', 'amount' => 3000],
                    ],
                ],
            ],
        ])->assertJsonPath('data.results.0.status', 'conflict');

        $this->assertSame(1, Transaction::where('client_uuid', $uuid)->count());
    }

    public function test_sync_partial_batch_failure_retry_and_corrected_record(): void
    {
        $this->openShift();
        $good = ['client_uuid'=>'550e8400-e29b-41d4-a716-446655440025','items'=>[['product_id'=>$this->product->id,'qty'=>1]],'payment_method'=>'card','payment_reference'=>'AUTH-OFF-1'];
        $bad = ['client_uuid'=>'550e8400-e29b-41d4-a716-446655440026','items'=>[['product_id'=>$this->product->id,'qty'=>1]],'payment_method'=>'split','tenders'=>[['method'=>'mercado_pago','amount'=>9000,'payment_reference'=>'MP-OFF-1']]];
        $this->postJson('/api/v1/pos/transactions/sync',['transactions'=>[$good,$bad]])
            ->assertJsonPath('data.results.0.status','synced')
            ->assertJsonPath('data.results.1.status','failed')
            ->assertJsonPath('data.results.1.code','payment_mismatch');
        $this->assertSame('AUTH-OFF-1', Transaction::where('client_uuid',$good['client_uuid'])->value('payment_reference'));
        $this->postJson('/api/v1/pos/transactions/sync',['transactions'=>[$good]])
            ->assertJsonPath('data.results.0.status','duplicate');
        $bad['tenders'][0]['amount']=10000;
        $this->postJson('/api/v1/pos/transactions/sync',['transactions'=>[$bad]])
            ->assertJsonPath('data.results.0.status','synced');
        $tx=Transaction::where('client_uuid',$bad['client_uuid'])->firstOrFail();
        $this->assertSame('MP-OFF-1',$tx->tenders()->value('payment_reference'));
        $this->assertDatabaseHas('money_entries',['document_id'=>$tx->id,'account_type'=>'mercado_pago','reference'=>'MP-OFF-1','amount_cents'=>1000000]);
    }
}
