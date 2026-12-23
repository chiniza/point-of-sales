<?php
namespace App\Services;
use App\Models\{ErpException,ExternalRef,IntegrationOutbox,MoneyEntry,OpeningBalance,PeriodClosing};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ErpClosingService {
 public function periodFor(string $kind, string $date): array {
  $d=CarbonImmutable::parse($date,'America/Monterrey');
  return match($kind){
   'day'=>[$d->startOfDay(),$d->startOfDay()],
   'fortnight'=>$d->day<=15?[$d->startOfMonth(),$d->startOfMonth()->addDays(14)]:[$d->startOfMonth()->addDays(15),$d->endOfMonth()->startOfDay()],
   'month'=>[$d->startOfMonth(),$d->endOfMonth()->startOfDay()],
   default=>throw ValidationException::withMessages(['kind'=>'Tipo de cierre inválido.'])};
 }
 public function commissionPayDate(string $date): string { $d=CarbonImmutable::parse($date,'America/Monterrey'); return ($d->day<=15?$d->startOfMonth()->addDays(21):$d->addMonthNoOverflow()->startOfMonth()->addDays(6))->toDateString(); }
 public function openException(array $d): ErpException {
  $kinds=['cash','money','inventory','sales','rentals','fiscal','purchases','system','security'];
  if(!in_array($d['kind']??null,$kinds,true)) throw ValidationException::withMessages(['kind'=>'Excepción inválida.']);
  return ErpException::create(array_merge(['status'=>'open','due_at'=>now('America/Monterrey')->addDay()],$d));
 }
 public function resolveException(int $id,int $userId,string $resolution): ErpException {
  return DB::transaction(function()use($id,$userId,$resolution){ $e=ErpException::lockForUpdate()->findOrFail($id);
   if($e->status!=='open') throw ValidationException::withMessages(['status'=>'Excepción ya resuelta.']);
   if((int)$e->created_by===$userId) throw ValidationException::withMessages(['resolved_by'=>'Quien crea no resuelve su excepción.']);
   $e->forceFill(['status'=>'resolved','resolution'=>$resolution,'resolved_by'=>$userId,'resolved_at'=>now()])->save(); return $e; });
 }
 public function close(string $kind,string $date,int $userId,?int $warehouseId=null): PeriodClosing {
  [$start,$end]=$this->periodFor($kind,$date);
  return DB::transaction(function()use($kind,$start,$end,$userId,$warehouseId){
   $open=ErpException::where('status','open')->where(fn($q)=>$q->whereNull('warehouse_id')->orWhere('warehouse_id',$warehouseId))->where('due_at','<',now())->count();
   if($open>0) throw ValidationException::withMessages(['exceptions'=>'Hay excepciones vencidas; resuélvelas antes de cerrar.']);
   $q=MoneyEntry::whereDate('posting_date','>=',$start->toDateString())->whereDate('posting_date','<=',$end->toDateString())->when($warehouseId,fn($q)=>$q->where('warehouse_id',$warehouseId));
   $snapshot=['kind'=>$kind,'warehouse_id'=>$warehouseId,'starts_on'=>$start->toDateString(),'ends_on'=>$end->toDateString(),'timezone'=>'America/Monterrey',
    'entries'=>(clone $q)->count(),'balance_cents'=>(int)(clone $q)->sum('amount_cents'),
    'by_account'=>(clone $q)->selectRaw('account_type,SUM(amount_cents) total')->groupBy('account_type')->pluck('total','account_type')->map(fn($v)=>(int)$v)->all(),
    'commission_pay_date'=>$kind==='fortnight'?$this->commissionPayDate($start->toDateString()):null];
   $version=(int)PeriodClosing::where(['kind'=>$kind,'warehouse_id'=>$warehouseId,'starts_on'=>$start->toDateString(),'ends_on'=>$end->toDateString()])->max('version')+1;
   return PeriodClosing::create(['kind'=>$kind,'warehouse_id'=>$warehouseId,'starts_on'=>$start->toDateString(),'ends_on'=>$end->toDateString(),'status'=>'closed','version'=>$version,'snapshot'=>$snapshot,'snapshot_hash'=>hash('sha256',json_encode($snapshot)),'closed_by'=>$userId,'closed_at'=>now()]);
  });
 }
 public function reopen(int $id,int $userId,string $reason): PeriodClosing {
  if(trim($reason)==='') throw ValidationException::withMessages(['reason'=>'Reabrir exige motivo.']);
  $c=PeriodClosing::findOrFail($id); $c->forceFill(['status'=>'reopened','reopen_reason'=>$reason,'reopened_by'=>$userId,'reopened_at'=>now()])->save(); return $c;
 }
 public function assertPostingOpen(string $postingDate,?int $warehouseId=null): void {
  $closed=PeriodClosing::where('status','closed')->whereDate('starts_on','<=',$postingDate)->whereDate('ends_on','>=',$postingDate)
   ->where(fn($q)=>$q->whereNull('warehouse_id')->orWhere('warehouse_id',$warehouseId))->exists();
  if($closed) throw ValidationException::withMessages(['posting_date'=>'Periodo cerrado; usa reversa en periodo abierto.']);
 }
 // Integraciones: PrestaShop crea orden, MSAPI consume hechos, MP liquida. Anti-eco e idempotente.
 public function ingestExternal(string $system,string $externalId,string $documentType,array $payload,?int $documentId=null): ExternalRef {
  if(!in_array($system,['prestashop','msapi','mercadopago'],true)) throw ValidationException::withMessages(['system'=>'Sistema no permitido.']);
  $hash=hash('sha256',json_encode($payload));
  return DB::transaction(function()use($system,$externalId,$documentType,$payload,$documentId,$hash){
   $row=ExternalRef::where(['system'=>$system,'external_id'=>$externalId])->lockForUpdate()->first();
   if($row){ if($row->payload_hash!==$hash) throw ValidationException::withMessages(['external_id'=>'Mismo ID externo con otro payload.']); return $row; }
   return ExternalRef::create(['system'=>$system,'external_id'=>$externalId,'origin'=>$system,'document_type'=>$documentType,'document_id'=>$documentId,'payload_hash'=>$hash,'payload'=>$payload]);
  });
 }
 public function enqueueOutbox(string $system,string $event,string $key,array $payload): IntegrationOutbox {
  if(isset($payload['buy_price'])||isset($payload['cost_cents'])) throw ValidationException::withMessages(['payload'=>'Integraciones nunca llevan costo.']);
  return IntegrationOutbox::firstOrCreate(['idempotency_key'=>$key],['system'=>$system,'event'=>$event,'payload'=>$payload,'status'=>'pending','available_at'=>now()]);
 }
 public function openingBalance(array $d): OpeningBalance {
  if((int)($d['prepared_by']??0)===(int)($d['signed_by']??0)) throw ValidationException::withMessages(['signed_by'=>'Apertura exige dos personas.']);
  $detail=$d['detail']??[]; $hash=hash('sha256',json_encode([$d['kind'],$d['warehouse_id']??null,$d['as_of'],$d['amount_cents'],$detail]));
  return OpeningBalance::firstOrCreate(['kind'=>$d['kind'],'warehouse_id'=>$d['warehouse_id']??null,'as_of'=>$d['as_of']],
   ['amount_cents'=>$d['amount_cents'],'detail'=>$detail,'snapshot_hash'=>$hash,'prepared_by'=>$d['prepared_by'],'signed_by'=>$d['signed_by'],'signed_at'=>now()]);
 }
}
