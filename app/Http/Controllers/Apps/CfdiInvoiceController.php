<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\CfdiInvoice;
use App\Models\Transaction;
use App\Services\Cfdi\CfdiInvoiceService;
use App\Services\Cfdi\Pac\PacManager;
use App\Support\CfdiCatalogs;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CfdiInvoiceController extends Controller
{
    public function __construct(private CfdiInvoiceService $service) {}

    private function catalogs(): array
    {
        return [
            'regimenes' => CfdiCatalogs::REGIMENES,
            'usos' => CfdiCatalogs::USOS_CFDI,
            'formasPago' => CfdiCatalogs::FORMAS_PAGO,
            'metodosPago' => CfdiCatalogs::METODOS_PAGO,
            'motivosCancelacion' => CfdiCatalogs::MOTIVOS_CANCELACION,
            'periodicidades' => CfdiCatalogs::PERIODICIDADES_GLOBAL,
            'pacDriver' => config('cfdi.pac.driver'),
            'pacPendiente' => app(PacManager::class)->pacPendiente(),
            'emisorConfigurado' => filled(config('cfdi.emisor.rfc')),
        ];
    }

    public function index(Request $request)
    {
        $invoices = CfdiInvoice::query()
            ->with(['transaction:id,invoice,grand_total', 'customer:id,name'])
            ->when($request->search, fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('folio', 'like', "%{$s}%")
                ->orWhere('receptor_rfc', 'like', "%{$s}%")
                ->orWhere('receptor_nombre', 'like', "%{$s}%")
                ->orWhere('uuid', 'like', "%{$s}%")))
            ->when($request->status, fn ($q, $s) => $q->where('status', $s))
            ->latest('fecha')
            ->paginate(20)
            ->withQueryString();

        // Remisiones pagadas recientes sin factura CFDI, para facturar.
        $pendientes = Transaction::query()
            ->where('payment_status', 'paid')
            ->whereDoesntHave('cfdiInvoice', fn ($q) => $q->where('status', '!=', 'cancelada'))
            ->whereDoesntHave('cfdiGlobalInvoices')
            ->with('customer:id,name,rfc,razon_social,regimen_fiscal,uso_cfdi,codigo_postal_fiscal,email_facturacion')
            ->latest()
            ->limit(50)
            ->get(['id', 'invoice', 'grand_total', 'payment_method', 'customer_id', 'warehouse_id', 'paid_at', 'created_at']);

        return Inertia::render('Dashboard/Cfdi/Index', [
            'invoices' => $invoices,
            'pendientes' => $pendientes,
            'catalogs' => $this->catalogs(),
            'filters' => $request->only(['search', 'status']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'transaction_id' => ['required', 'exists:transactions,id'],
            'rfc' => ['required', 'string', 'max:13'],
            'nombre' => ['required', 'string', 'max:300'],
            'regimen' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::REGIMENES))],
            'cp' => ['required', 'string', 'regex:/^\d{5}$/'],
            'uso_cfdi' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::USOS_CFDI))],
            'email' => ['nullable', 'email'],
            'metodo_pago' => ['nullable', 'in:PUE,PPD'],
            'forma_pago' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::FORMAS_PAGO))],
        ]);

        $invoice = $this->service->createFromTransaction(
            Transaction::findOrFail($data['transaction_id']),
            $data,
            ['metodo_pago' => $data['metodo_pago'] ?? 'PUE', 'forma_pago' => $data['forma_pago'] ?? null, 'created_by' => $request->user()?->id]
        );

        return back()->with('success', "Factura {$invoice->serie}-{$invoice->folio} generada: pendiente de timbrar (PAC no configurado).");
    }

    public function storeGlobal(Request $request)
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'periodicidad' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::PERIODICIDADES_GLOBAL))],
        ]);

        $invoice = $this->service->createGlobal(
            $data['fecha'],
            $data['periodicidad'] ?? '01',
            null,
            $request->user()?->id
        );

        return back()->with('success', "Factura global {$invoice->serie}-{$invoice->folio} generada: pendiente de timbrar.");
    }

    public function cancel(Request $request, CfdiInvoice $cfdiInvoice)
    {
        $data = $request->validate([
            'motivo' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::MOTIVOS_CANCELACION))],
            'folio_sustitucion' => ['nullable', 'string', 'uuid'],
        ]);
        $this->service->cancel($cfdiInvoice, $data['motivo'], $data['folio_sustitucion'] ?? null);

        return back()->with('success', 'Factura cancelada.');
    }

    public function payment(Request $request, CfdiInvoice $cfdiInvoice)
    {
        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01'],
            'forma_pago' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::FORMAS_PAGO))],
            'fecha_pago' => ['nullable', 'date', 'before_or_equal:today'],
            'num_operacion' => ['nullable', 'string', 'max:100'],
        ]);
        $rep = $this->service->registerPayment($cfdiInvoice, $data, $request->user()?->id);

        return back()->with('success', "Complemento de pago {$rep->serie}-{$rep->folio} generado: pendiente de timbrar.");
    }

    public function retryStamp(CfdiInvoice $cfdiInvoice)
    {
        $invoice = $this->service->retryStamp($cfdiInvoice);

        return back()->with('success', $invoice->isTimbrada()
            ? "Factura timbrada: {$invoice->uuid}"
            : 'Sigue pendiente de timbrar: PAC no configurado.');
    }

    public function downloadXml(CfdiInvoice $cfdiInvoice)
    {
        $xml = $cfdiInvoice->xml_timbrado ?: $cfdiInvoice->xml;
        abort_if(empty($xml), 404, 'Esta factura aún no tiene XML.');
        $suffix = $cfdiInvoice->xml_timbrado ? '' : '-SIN-TIMBRAR';

        return response($xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => "attachment; filename=\"CFDI-{$cfdiInvoice->serie}{$cfdiInvoice->folio}{$suffix}.xml\"",
        ]);
    }

    public function downloadPdf(CfdiInvoice $cfdiInvoice)
    {
        $cfdiInvoice->load('items', 'payments.documents');
        $pdf = Pdf::loadView('cfdi.pdf', ['invoice' => $cfdiInvoice]);

        return $pdf->download("CFDI-{$cfdiInvoice->serie}{$cfdiInvoice->folio}.pdf");
    }
}
