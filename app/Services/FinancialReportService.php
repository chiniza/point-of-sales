<?php
namespace App\Services;
use App\Models\MoneyEntry;
use Illuminate\Support\Carbon;
/** P&L y tesorería derivados SOLO del ledger en centavos. */
class FinancialReportService {
 public function treasury(?int $warehouseId=null): array {
  $q=MoneyEntry::query()->when($warehouseId,fn($q)=>$q->where('warehouse_id',$warehouseId));
  $by=(clone $q)->selectRaw('account_type,SUM(amount_cents) t')->groupBy('account_type')->pluck('t','account_type')->map(fn($v)=>(int)$v)->all();
  return ['by_account_cents'=>$by,'total_cents'=>(int)array_sum($by),
   'cash_cents'=>(int)($by['cash']??0),'bank_cents'=>(int)($by['bank']??0),
   'mercado_pago_cents'=>(int)($by['mercado_pago']??0),'terminal_cents'=>(int)($by['terminal']??0),
   'liabilities_cents'=>(int)(($by['rental_deposit_liability']??0)+($by['advance_liability']??0)+($by['commission_liability']??0))];
 }
 /** Concilia referencias manuales MP/terminal/transferencia contra ledger. */
 public function reconcileReferences(array $external): array {
  $rows=MoneyEntry::query()->whereIn('method',['card','mercado_pago','bank_transfer'])->whereNotNull('reference')->get();
  $by=[]; foreach($rows as $r) $by[strtolower($r->method.'|'.$r->reference)][]=$r;
  $matched=[];$missing=[];$mismatch=[];
  foreach($external as $e){
   $key=strtolower(($e['method']??'').'|'.trim((string)($e['reference']??'')));
   if(empty($by[$key])){$missing[]=$e;continue;}
   $entry=array_shift($by[$key]);
   if(isset($e['amount_cents']) && (int)$e['amount_cents']!==(int)$entry->amount_cents) $mismatch[]=['external'=>$e,'ledger_amount_cents'=>(int)$entry->amount_cents,'document_id'=>$entry->document_id];
   else $matched[]=['method'=>$entry->method,'reference'=>$entry->reference,'amount_cents'=>(int)$entry->amount_cents,'document_id'=>$entry->document_id];
  }
  $unexpected=[]; foreach($by as $left) foreach($left as $r) $unexpected[]=['method'=>$r->method,'reference'=>$r->reference,'amount_cents'=>(int)$r->amount_cents,'document_id'=>$r->document_id];
  $duplicates=collect($rows)->groupBy(fn($r)=>strtolower($r->method.'|'.$r->reference))->filter(fn($g)=>$g->count()>1)->keys()->values()->all();
  return ['matched'=>$matched,'missing_in_ledger'=>$missing,'amount_mismatch'=>$mismatch,'unexpected_in_ledger'=>$unexpected,'duplicate_references'=>$duplicates,'balanced'=>$missing===[]&&$mismatch===[]&&$unexpected===[]&&$duplicates===[]];
 }
 public function profitAndLoss(Carbon $from,Carbon $to,?int $warehouseId=null): array {
  $q=MoneyEntry::query()->whereBetween('posting_date',[$from->toDateString(),$to->toDateString()])
    ->when($warehouseId,fn($q)=>$q->where('warehouse_id',$warehouseId));
  $sum=fn(array $types)=>(int)(clone $q)->whereIn('document_type',$types)->sum('amount_cents');
  $sales=$sum(['sale','sale_return']); $cogs=abs($sum(['cogs'])); $expenses=abs($sum(['expense','petty_expense']));
  $commissions=abs($sum(['commission'])); $rentals=$sum(['rental','rental_return']);
  $gross=$sales+$rentals-$cogs;
  return ['sales_cents'=>$sales,'rentals_cents'=>$rentals,'cogs_cents'=>$cogs,'gross_profit_cents'=>$gross,
   'expenses_cents'=>$expenses,'commissions_cents'=>$commissions,'net_profit_cents'=>$gross-$expenses-$commissions,
   'margin_percent'=>($sales+$rentals)>0?round($gross*100/($sales+$rentals),2):null];
 }
}
