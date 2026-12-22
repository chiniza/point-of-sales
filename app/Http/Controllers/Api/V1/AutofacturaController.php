<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CfdiInvoiceResource;
use App\Http\Traits\ApiResponder;
use App\Services\Cfdi\CfdiInvoiceService;
use App\Support\CfdiCatalogs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Autofactura pública por API (sin auth, con throttle como el portal web):
 * el cliente factura su ticket con folio + total.
 */
class AutofacturaController extends Controller
{
    use ApiResponder;

    public function __construct(private readonly CfdiInvoiceService $service) {}

    /** GET /api/v1/autofactura — catálogos y plazo para el formulario. */
    public function show(): JsonResponse
    {
        return $this->ok([
            'catalogs' => [
                'regimenes' => CfdiCatalogs::REGIMENES,
                'usos_cfdi' => CfdiCatalogs::USOS_CFDI,
            ],
            'dias' => config('cfdi.autofactura_dias'),
        ]);
    }

    /** POST /api/v1/autofactura */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'folio_ticket' => ['required', 'string', 'max:100'],
            'total' => ['required', 'numeric', 'min:0'],
            'rfc' => ['required', 'string', 'max:13'],
            'nombre' => ['required', 'string', 'max:300'],
            'regimen' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::REGIMENES))],
            'cp' => ['required', 'string', 'regex:/^\d{5}$/'],
            'uso_cfdi' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::USOS_CFDI))],
            'email' => ['nullable', 'email'],
        ]);

        $invoice = $this->service->autofactura($data);

        return $this->created(new CfdiInvoiceResource($invoice->load('items')), $invoice->isTimbrada()
            ? "Factura {$invoice->serie}-{$invoice->folio} timbrada: {$invoice->uuid}"
            : "Factura {$invoice->serie}-{$invoice->folio} generada: pendiente de timbrar.");
    }
}
