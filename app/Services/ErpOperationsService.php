<?php
namespace App\Services;
use App\Models\{MoneyEntry,Payable,StockOpname};
use App\Support\CfdiCatalogs;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
class ErpOperationsService {
 public function fiscalErrors(array $d): array { $e=[]; $tipo=$d['tipo_persona']??null; $rfc=strtoupper(trim($d['rfc']??'')); $reg=$d['regimen_fiscal']??null; $uso=$d['uso_cfdi']??null;
  if($tipo && !in_array($tipo,['F','M'],true)) $e['tipo_persona']='Tipo de persona inválido.';
  if($tipo && $rfc && !CfdiCatalogs::esRfcGenerico($rfc) && (($tipo==='M') !== (mb_strlen($rfc)===12))) $e['rfc']='RFC no corresponde al tipo de persona.';
  if($tipo && $reg && !array_key_exists($reg,CfdiCatalogs::regimenesParaPersona($tipo))) $e['regimen_fiscal']='Régimen no disponible para ese tipo de persona.';
  if($reg && $uso && !array_key_exists($uso,CfdiCatalogs::usosParaRegimen($reg))) $e['uso_cfdi']='Uso CFDI no disponible para ese régimen.';
  return $e; }
 public function threeWayMatch(Payable $p, ?string $uuid=null, ?int $invoiceCents=null, ?int $userId=null): string {
  if($uuid && Payable::where('supplier_invoice_uuid',$uuid)->whereKeyNot($p->id)->exists()) throw ValidationException::withMessages(['supplier_invoice_uuid'=>'UUID ya ligado a otra CxP.']);
  $receivedCents=(int)round(((float)$p->total)*100); $status='pending_invoice';
  if($uuid && $invoiceCents!==null) $status=abs($invoiceCents-$receivedCents)<=1?'matched':'variance';
  $p->forceFill(['supplier_invoice_uuid'=>$uuid,'supplier_invoice_total_cents'=>$invoiceCents,'match_status'=>$status,'matched_by'=>$status==='matched'?$userId:null,'matched_at'=>$status==='matched'?now():null])->save(); return $status; }
 public function idempotent(string $scope,string $key,array $payload,callable $fn): mixed { $hash=hash('sha256',json_encode($payload));
  return DB::transaction(function()use($scope,$key,$hash,$fn){ $row=DB::table('idempotency_keys')->where('key',$key)->lockForUpdate()->first();
   if($row){ if($row->scope!==$scope||$row->request_hash!==$hash) throw ValidationException::withMessages(['idempotency_key'=>'Idempotency-Key reutilizada con otro payload.']); return json_decode($row->response,true); }
   $result=$fn(); DB::table('idempotency_keys')->insert(['scope'=>$scope,'key'=>$key,'request_hash'=>$hash,'status'=>'completed','response'=>json_encode($result),'created_at'=>now(),'updated_at'=>now()]); return $result; }); }
 public function denominationTotalCents(array $denoms): int { $allowed=[100000,50000,20000,10000,5000,2000,1000,500,200,100,50]; $total=0;
  foreach($denoms as $cents=>$qty){ if(!in_array((int)$cents,$allowed,true)||(int)$qty<0) throw ValidationException::withMessages(['denominations'=>'Denominación inválida.']); $total+=(int)$cents*(int)$qty; } return $total; }
 public function blindCountPayload(StockOpname $o): array { return $o->items->map(fn($i)=>['id'=>$i->id,'product_id'=>$i->product_id,'physical_stock'=>$i->physical_stock])->all(); }
 public function validateBlindCount(StockOpname $o,int $counterId,?int $approverId=null): void { $o->loadMissing('items');
  if($o->blind_count && !$o->items->contains(fn($i)=>(bool)($i->is_trap??false) && (int)$i->system_stock===0)) throw ValidationException::withMessages(['items'=>'Conteo ciego exige al menos una trampa en cero.']);
  foreach($o->items as $i){ if(($i->is_trap??false) && (int)($i->physical_stock??0)!==0) throw ValidationException::withMessages(['items'=>'Trampa falló: se contó existencia en producto en cero.']); }
  if($approverId!==null && $approverId===$counterId) throw ValidationException::withMessages(['approved_by'=>'Quien cuenta no aprueba su conteo.']); }
 public function ledgerReport(?int $warehouseId=null): array { $q=MoneyEntry::query()->when($warehouseId,fn($q)=>$q->where('warehouse_id',$warehouseId));
  return ['balance_cents'=>(int)(clone $q)->sum('amount_cents'),'by_account'=>(clone $q)->selectRaw('account_type,SUM(amount_cents) total_cents')->groupBy('account_type')->pluck('total_cents','account_type')->map(fn($v)=>(int)$v)->all(),'by_document'=>(clone $q)->selectRaw('document_type,SUM(amount_cents) total_cents')->groupBy('document_type')->pluck('total_cents','document_type')->map(fn($v)=>(int)$v)->all()]; }
}
