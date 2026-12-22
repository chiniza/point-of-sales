<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\CfdiInvoice;
use App\Models\Transaction;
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
            'regimen' => ['required', 'string', 'size:3'],
            'cp' => ['required', 'string', 'size:5'],
            'uso_cfdi' => ['required', 'string', 'max:4'],
            'email' => ['nullable', 'email'],
        ]);

        $transaction = Transaction::where('invoice', trim($data['folio_ticket']))->first();
        if (! $transaction || abs((float) $transaction->grand_total - (float) $data['total']) > 0.01) {
            return back()->withErrors(['folio_ticket' => 'No encontramos un ticket con ese folio y total. Revisa los datos de tu ticket.'])->withInput();
        }
        if ($transaction->created_at->lt(now()->subDays((int) config('cfdi.autofactura_dias')))) {
            return back()->withErrors(['folio_ticket' => 'El plazo para autofacturar este ticket ya venció.'])->withInput();
        }

        $invoice = $this->service->createFromTransaction($transaction, $data);

        return Inertia::render('Public/Autofactura', [
            'catalogs' => ['regimenes' => CfdiCatalogs::REGIMENES, 'usos' => CfdiCatalogs::USOS_CFDI],
            'dias' => config('cfdi.autofactura_dias'),
            'factura' => [
                'serie' => $invoice->serie,
                'folio' => $invoice->folio,
                'status' => $invoice->status,
                'uuid' => $invoice->uuid,
                'total' => (float) $invoice->total,
            ],
        ]);
    }
}
