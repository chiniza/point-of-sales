<?php
namespace App\Services\Cfdi\Pac;
use App\Models\CfdiInvoice;
/** PAC fake SOLO contrato dev/test: UUID determinista marcado fake, jamás producción. */
class FakePacDriver implements PacDriver {
 public function stamp(CfdiInvoice $invoice,string $xml): array {
  if(app()->environment('production') || !config('cfdi.pac.fake.enabled')) return ['status'=>'error','uuid'=>null,'xml_timbrado'=>null,'response'=>['driver'=>'fake'],'error'=>'PAC fake deshabilitado fuera de dev/test.'];
  $h=hash('sha256',$invoice->id.'|'.$xml);
  $uuid=sprintf('%s-%s-4%s-%s-%s',substr($h,0,8),substr($h,8,4),substr($h,13,3),substr($h,16,4),substr($h,20,12));
  return ['status'=>'timbrada','uuid'=>strtoupper($uuid),'xml_timbrado'=>$xml,'response'=>['driver'=>'fake','fake'=>true,'mensaje'=>'Timbre FAKE de contrato, no válido ante SAT'],'error'=>null];
 }
 public function cancel(CfdiInvoice $invoice,string $motivo,?string $folioSustitucion): array {
  if(app()->environment('production') || !config('cfdi.pac.fake.enabled')) return ['status'=>'error','response'=>['driver'=>'fake'],'error'=>'PAC fake deshabilitado fuera de dev/test.'];
  return ['status'=>'cancelada','response'=>['driver'=>'fake','fake'=>true,'motivo'=>$motivo,'folio_sustitucion'=>$folioSustitucion],'error'=>null];
 }
}
