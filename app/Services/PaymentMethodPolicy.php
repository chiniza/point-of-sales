<?php
namespace App\Services;
use App\Models\BankAccount;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use Illuminate\Validation\ValidationException;
class PaymentMethodPolicy {
 public function assertAvailable(?Outlet $outlet,string $method,string $direction='collect',?int $bankAccountId=null,string $field='payment_method'): void {
  $method=strtolower(trim($method)); $allowed=$direction==='pay'?['cash','bank_transfer']:['cash','card','bank_transfer','mercado_pago'];
  if(!in_array($method,$allowed,true)) throw ValidationException::withMessages([$field=>'Método no permitido para '.($direction==='pay'?'pagar':'cobrar').'. Elige '.implode(', ',$allowed).'.']);
  $setting=PaymentSetting::forOutlet($outlet) ?? new PaymentSetting;
  $ready=$method==='bank_transfer' ? $setting->isBankTransferReady($outlet) : $setting->isMethodEnabled($method);
  if(!$ready) throw ValidationException::withMessages([$field=>'El método '.$method.' no está habilitado/listo en esta sucursal. No se registró el movimiento; habilítalo en Configuración de pagos o elige otro.']);
  if($method==='bank_transfer'){
   if($bankAccountId){ if(!BankAccount::active()->forOutlet($outlet)->whereKey($bankAccountId)->exists()) throw ValidationException::withMessages(['bank_account_id'=>'La cuenta bancaria no está activa en esta sucursal.']); }
   elseif(BankAccount::active()->forOutlet($outlet)->exists()) throw ValidationException::withMessages(['bank_account_id'=>'Selecciona la cuenta bancaria destino/origen de la transferencia.']);
  }
 }
}
