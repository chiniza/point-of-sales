<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
/** Apartado y venta cruzada: reserva real contra disponible del almacén origen. */
class StockReservationService {
 public function available(int $productId,int $warehouseId): int {
  $stock=(int)(DB::table('product_warehouse')->where('product_id',$productId)->where('warehouse_id',$warehouseId)->value('stock')??0);
  $reserved=(int)DB::table('stock_reservations')->where('product_id',$productId)->where('source_warehouse_id',$warehouseId)
    ->where('status','active')->where(fn($q)=>$q->whereNull('expires_at')->orWhere('expires_at','>',now()))->sum('qty');
  return $stock-$reserved;
 }
 public function reserve(array $d): object {
  return DB::transaction(function() use($d){
   if(!in_array($d['kind'],['layaway','cross_branch'],true)) throw ValidationException::withMessages(['kind'=>'Tipo de reserva inválido.']);
   if(($d['kind']==='layaway') && empty($d['customer_id'])) throw ValidationException::withMessages(['customer_id'=>'Apartado exige cliente registrado.']);
   if(($d['kind']==='cross_branch') && empty($d['selling_warehouse_id'])) throw ValidationException::withMessages(['selling_warehouse_id'=>'Venta cruzada exige sucursal vendedora.']);
   DB::table('product_warehouse')->where('product_id',$d['product_id'])->where('warehouse_id',$d['source_warehouse_id'])->lockForUpdate()->first();
   if($this->available((int)$d['product_id'],(int)$d['source_warehouse_id']) < (int)$d['qty'])
    throw ValidationException::withMessages(['qty'=>'Sin disponible suficiente en almacén origen.']);
   $id=DB::table('stock_reservations')->insertGetId($d+['folio'=>($d['kind']==='layaway'?'APA-':'VCX-').strtoupper(substr(md5(json_encode($d).microtime(true)),0,8)),'status'=>'active','created_at'=>now(),'updated_at'=>now()]);
   if((int)($d['advance_cents']??0)>0) app(MoneyLedgerService::class)->record(['idempotency_key'=>'reservation-advance-'.$id,'account_type'=>'advance_liability','warehouse_id'=>$d['selling_warehouse_id']??$d['source_warehouse_id'],'document_type'=>'layaway_advance','document_id'=>$id,'amount_cents'=>(int)$d['advance_cents']]);
   return DB::table('stock_reservations')->find($id);
  });
 }
 public function release(int $id,string $status='released'): void {
  if(!in_array($status,['released','expired','fulfilled','cancelled'],true)) throw new \DomainException('Estado inválido.');
  DB::table('stock_reservations')->where('id',$id)->where('status','active')->update(['status'=>$status,'updated_at'=>now()]);
 }
}
