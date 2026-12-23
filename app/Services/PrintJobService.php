<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
/** Impresión como job idempotente: original una vez, copia marcada sin cajón. */
class PrintJobService {
 public function enqueue(string $key,string $docType,?int $docId,?int $registerId=null,bool $copy=false,?int $userId=null): object {
  $existing=DB::table('print_jobs')->where('idempotency_key',$key)->first();
  if($existing) return $existing;
  $id=DB::table('print_jobs')->insertGetId(['idempotency_key'=>$key,'cash_register_id'=>$registerId,'document_type'=>$docType,'document_id'=>$docId,'kind'=>$copy?'copy':'original','open_drawer'=>!$copy,'status'=>'pending','created_by'=>$userId,'created_at'=>now(),'updated_at'=>now()]);
  return DB::table('print_jobs')->find($id);
 }
 public function markPrinted(int $id): void { DB::table('print_jobs')->where('id',$id)->update(['status'=>'printed','printed_at'=>now(),'attempts'=>DB::raw('attempts+1'),'updated_at'=>now()]); }
 public function markFailed(int $id,string $error): void { DB::table('print_jobs')->where('id',$id)->update(['status'=>'failed','last_error'=>$error,'attempts'=>DB::raw('attempts+1'),'updated_at'=>now()]); }
}
