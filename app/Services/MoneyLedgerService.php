<?php
namespace App\Services;
use App\Models\MoneyEntry;
use Illuminate\Support\Facades\DB;
class MoneyLedgerService {
 public function record(array $d): MoneyEntry {
  return DB::transaction(function () use ($d) {
   $existing=MoneyEntry::where('idempotency_key',$d['idempotency_key'])->lockForUpdate()->first();
   if ($existing) {
    if ((int)$existing->amount_cents !== (int)$d['amount_cents'] || $existing->document_type !== $d['document_type'] || (int)$existing->document_id !== (int)($d['document_id']??0)) {
     throw new \DomainException('Idempotency-Key reutilizada con otro monto/documento.');
    }
    return $existing;
   }
   return MoneyEntry::create($d + ['currency'=>'MXN','document_date'=>now()->toDateString(),'posting_date'=>now()->toDateString()]);
  });
 }
 public function balanceCents(string $accountType, ?int $accountId=null): int {
  return (int) MoneyEntry::where('account_type',$accountType)->when($accountId,fn($q)=>$q->where('account_id',$accountId))->sum('amount_cents');
 }
}
