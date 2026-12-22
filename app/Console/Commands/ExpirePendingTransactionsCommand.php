<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\Transaction;
use App\Services\StockMutationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpirePendingTransactionsCommand extends Command
{
    protected $signature = 'transactions:expire {--hours=24} {--dry-run}';

    protected $description = 'Vence las transacciones de pasarela atoradas en pago pendiente y repone sus artículos';

    public function handle(StockMutationService $stockMutationService): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $dryRun = (bool) $this->option('dry-run');

        $cutoff = now()->subHours($hours);

        $transactions = Transaction::query()
            ->whereIn('payment_method', ['midtrans', 'xendit', 'qris', 'bank_transfer'])
            ->where('payment_status', 'pending')
            ->where('created_at', '<', $cutoff)
            ->with(['details.product.components', 'details.batchAllocations'])
            ->orderBy('id')
            ->get();

        if ($transactions->isEmpty()) {
            $this->info('No hay transacciones de pasarela pendientes de más de '.$hours.' horas.');

            return self::SUCCESS;
        }

        if ($dryRun) {
            foreach ($transactions as $transaction) {
                $this->line("[simulación] {$transaction->invoice} ({$transaction->payment_method}, creada {$transaction->created_at})");
            }
            $this->info($transactions->count().' transacción(es) vencerían.');

            return self::SUCCESS;
        }

        $expired = 0;

        foreach ($transactions as $transaction) {
            try {
                DB::transaction(function () use ($transaction, $stockMutationService, &$expired) {
                    $locked = Transaction::query()
                        ->lockForUpdate()
                        ->with(['details.product.components', 'details.batchAllocations'])
                        ->findOrFail($transaction->id);

                    // Lost the race with a webhook: status changed meanwhile.
                    if ($locked->payment_status !== PaymentStatus::Pending) {
                        return;
                    }

                    foreach ($locked->details as $detail) {
                        $product = $detail->product;

                        if (! $product) {
                            continue;
                        }

                        $warehouseId = $locked->warehouse_id;

                        // Stock effect is in base units: selling qty x conversion factor.
                        $baseQty = $detail->baseQuantity();

                        $this->restock($product, $warehouseId, $baseQty);

                        foreach ($detail->batchAllocations as $allocation) {
                            DB::table('product_batches')
                                ->where('id', $allocation->product_batch_id)
                                ->increment('stock', $allocation->qty);
                        }

                        $stockMutationService->recordMutation(
                            product: $product,
                            warehouseId: $warehouseId,
                            referenceType: 'transaction_expire',
                            referenceId: $locked->id,
                            mutationType: 'in',
                            qty: $baseQty,
                            stockBefore: $this->stockAfterBefore($product, $warehouseId, $baseQty),
                            stockAfter: $this->stockAfterBefore($product, $warehouseId, 0),
                            notes: "Vencimiento automático del pago {$locked->invoice}",
                            userId: null,
                        );
                    }

                    $locked->update([
                        'payment_status' => 'failed',
                        'note' => trim(($locked->note ? $locked->note.' | ' : '').
                            'Cancelada automáticamente: el pago no se recibió dentro del plazo.'),
                    ]);

                    $expired++;
                });
            } catch (\Throwable $e) {
                report($e);
                $this->error("No se pudo vencer {$transaction->invoice}: {$e->getMessage()}");
            }
        }

        $this->info("Vencieron {$expired} transacción(es).");

        return self::SUCCESS;
    }

    private function restock($product, ?int $warehouseId, int $qty): void
    {
        if ($product->is_composite) {
            foreach ($product->components as $component) {
                $componentQty = (int) round((float) $component->pivot->qty * $qty);
                $this->restock($component, $warehouseId, $componentQty);
            }

            return;
        }

        if ($warehouseId) {
            DB::table('product_warehouse')
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->increment('stock', $qty);
        }

        $product->increment('stock', $qty);
    }

    // ponytail: re-reads stock per detail; fine for an hourly batch of few rows
    private function stockAfterBefore($product, ?int $warehouseId, int $offset): int
    {
        $current = (int) ($warehouseId
            ? DB::table('product_warehouse')
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->value('stock')
            : $product->fresh()->stock);

        return $current - $offset;
    }
}
