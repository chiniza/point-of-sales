<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
/** Opt-in por finalidad. Sin registro = no promos/cobranza; transaccional solo con opt-in explícito también. */
class WhatsAppConsentService {
 public function set(int $customerId,string $purpose,bool $granted,string $source='pos'): void {
  if(!in_array($purpose,['transactional','collections','promos'],true)) throw new \DomainException('Finalidad inválida.');
  DB::table('whatsapp_consents')->updateOrInsert(['customer_id'=>$customerId,'purpose'=>$purpose],
   ['granted'=>$granted,'source'=>$source,'granted_at'=>$granted?now():null,'revoked_at'=>$granted?null:now(),'updated_at'=>now(),'created_at'=>now()]);
 }
 public function allows(?int $customerId,string $purpose): bool {
  if(!$customerId||!Schema::hasTable('whatsapp_consents')) return false;
  return (bool)DB::table('whatsapp_consents')->where('customer_id',$customerId)->where('purpose',$purpose)->value('granted');
 }
}
