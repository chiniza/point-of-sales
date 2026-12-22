<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'no_telp' => $this->no_telp,
            'address' => $this->address,
            'is_loyalty_member' => (bool) $this->is_loyalty_member,
            'member_code' => $this->member_code,
            'loyalty_tier' => $this->loyalty_tier,
            'loyalty_points' => (int) $this->loyalty_points,
            'loyalty_total_spent' => (float) $this->loyalty_total_spent,
            'loyalty_transaction_count' => (int) $this->loyalty_transaction_count,
            'loyalty_member_since' => optional($this->loyalty_member_since)->toISOString(),
            'last_purchase_at' => optional($this->last_purchase_at)->toISOString(),
            'price_list_id' => $this->price_list_id !== null ? (int) $this->price_list_id : null,
            'price_list' => $this->whenLoaded('priceList', fn () => $this->priceList ? [
                'id' => $this->priceList->id,
                'name' => $this->priceList->name,
                'slug' => $this->priceList->slug,
            ] : null),
            // Crédito: solo clientes registrados (Venta a Público no).
            'credit_limit' => $this->credit_limit !== null ? (int) $this->credit_limit : null,
            'allows_credit' => $this->allowsCredit(),
            'outstanding_credit' => $this->outstandingCredit(),
            // Datos fiscales (CFDI)
            'rfc' => $this->rfc,
            'razon_social' => $this->razon_social,
            'regimen_fiscal' => $this->regimen_fiscal,
            'uso_cfdi' => $this->uso_cfdi,
            'codigo_postal_fiscal' => $this->codigo_postal_fiscal,
            'email_facturacion' => $this->email_facturacion,
            'region' => [
                'province' => $this->province_name,
                'regency' => $this->regency_name,
                'district' => $this->district_name,
                'village' => $this->village_name,
            ],
            'created_at' => optional($this->created_at)->toISOString(),
        ];
    }
}
