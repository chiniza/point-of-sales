<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\Cfdi\CfdiInvoiceService;
use App\Support\CfdiCatalogs;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Portal público de autofactura: el cliente factura su ticket con folio + total. */
class AutofacturaController extends Controller
{
    public function __construct(private CfdiInvoiceService $service) {}

    public function show()
    {
        return Inertia::render('Public/Autofactura', [
            'catalogs' => [
                'regimenes' => CfdiCatalogs::REGIMENES,
                'usos' => CfdiCatalogs::USOS_CFDI,
            ],
            'dias' => config('cfdi.autofactura_dias'),
        ]);
    }

    public function store(Request $request)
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

        // ValidationException -> redirect back con errores (mismo comportamiento).
        $invoice = $this->service->autofactura($data);

        return Inertia::render('Public/Autofactura', [
            'catalogs' => ['regimenes' => CfdiCatalogs::REGIMENES, 'usos' => CfdiCatalogs::USOS_CFDI],
            'dias' => config('cfdi.autofactura_dias'),
            'factura' => [
                'serie' => $invoice->serie,
                'folio' => $invoice->folio,
                'status' => $invoice->status,
                'uuid' => $invoice->uuid,
                'total' => (float) $invoice->total,
                'email' => $invoice->receptor_email,
            ],
        ]);
    }
}
