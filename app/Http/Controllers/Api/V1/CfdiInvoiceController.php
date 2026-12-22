<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CfdiInvoiceResource;
use App\Http\Traits\ApiResponder;
use App\Models\CfdiInvoice;
use App\Models\Transaction;
use App\Services\Cfdi\CfdiInvoiceService;
use App\Services\Cfdi\Pac\PacManager;
use App\Support\CfdiCatalogs;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Facturación CFDI 4.0 por API: facturar venta, global, cancelar,
 * complemento de pago (REP), reintentar timbrado y descargar XML/PDF.
 * Misma lógica que el dashboard vía CfdiInvoiceService.
 */
class CfdiInvoiceController extends Controller
{
    use ApiResponder;

    public function __construct(private readonly CfdiInvoiceService $service) {}

    /** GET /api/v1/cfdi/catalogs — catálogos SAT usados por TMHC. */
    public function catalogs(): JsonResponse
    {
        return $this->ok([
            'regimenes' => CfdiCatalogs::REGIMENES,
            'usos_cfdi' => CfdiCatalogs::USOS_CFDI,
            'formas_pago' => CfdiCatalogs::FORMAS_PAGO,
            'metodos_pago' => CfdiCatalogs::METODOS_PAGO,
            'motivos_cancelacion' => CfdiCatalogs::MOTIVOS_CANCELACION,
            'periodicidades_global' => CfdiCatalogs::PERIODICIDADES_GLOBAL,
            'pac_driver' => config('cfdi.pac.driver'),
            // Único pendiente del módulo: contratar PAC + su llamada HTTP.
            'pac_pendiente' => app(PacManager::class)->pacPendiente(),
            'emisor_configurado' => filled(config('cfdi.emisor.rfc')),
        ]);
    }

    /** GET /api/v1/cfdi?search=&status=&tipo=&es_global=&per_page= */
    public function index(Request $request): JsonResponse
    {
        $invoices = CfdiInvoice::query()
            ->with(['transaction:id,invoice,grand_total', 'customer:id,name'])
            ->when($request->string('search')->toString(), fn ($q, $s) => $q->where(fn ($w) => $w
                ->where('folio', 'like', "%{$s}%")
                ->orWhere('receptor_rfc', 'like', "%{$s}%")
                ->orWhere('receptor_nombre', 'like', "%{$s}%")
                ->orWhere('uuid', 'like', "%{$s}%")))
            ->when($request->string('status')->toString(), fn ($q, $s) => $q->where('status', $s))
            ->when($request->string('tipo')->toString(), fn ($q, $t) => $q->where('tipo', $t))
            ->when($request->has('es_global'), fn ($q) => $q->where('es_global', $request->boolean('es_global')))
            ->latest('fecha')
            ->paginate($this->perPage());

        return $this->paginated($invoices, CfdiInvoiceResource::collection($invoices));
    }

    /** GET /api/v1/cfdi/pending-transactions — remisiones pagadas sin factura CFDI. */
    public function pendingTransactions(): JsonResponse
    {
        $pendientes = Transaction::query()
            ->where('payment_status', 'paid')
            ->whereDoesntHave('cfdiInvoice', fn ($q) => $q->where('status', '!=', 'cancelada'))
            ->whereDoesntHave('cfdiGlobalInvoices')
            ->with('customer:id,name,rfc,razon_social,regimen_fiscal,uso_cfdi,codigo_postal_fiscal,email_facturacion')
            ->latest()
            ->limit(50)
            ->get(['id', 'invoice', 'grand_total', 'payment_method', 'customer_id', 'warehouse_id', 'paid_at', 'created_at']);

        return $this->ok($pendientes);
    }

    /** GET /api/v1/cfdi/{cfdiInvoice} */
    public function show(CfdiInvoice $cfdiInvoice): JsonResponse
    {
        return $this->ok(new CfdiInvoiceResource($this->load($cfdiInvoice)));
    }

    /** POST /api/v1/cfdi — facturar una venta. */
    public function store(Request $request): JsonResponse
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

        return $this->created(new CfdiInvoiceResource($this->load($invoice)), $invoice->isTimbrada()
            ? "Factura {$invoice->serie}-{$invoice->folio} timbrada: {$invoice->uuid}"
            : "Factura {$invoice->serie}-{$invoice->folio} generada: pendiente de timbrar (PAC no configurado).");
    }

    /** POST /api/v1/cfdi/global — factura global del día/periodo. */
    public function storeGlobal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'periodicidad' => ['nullable', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::PERIODICIDADES_GLOBAL))],
            'warehouse_id' => ['nullable', 'exists:warehouses,id'],
        ]);

        $invoice = $this->service->createGlobal(
            $data['fecha'],
            $data['periodicidad'] ?? '01',
            $data['warehouse_id'] ?? null,
            $request->user()?->id
        );

        return $this->created(new CfdiInvoiceResource($this->load($invoice)), "Factura global {$invoice->serie}-{$invoice->folio} generada: pendiente de timbrar.");
    }

    /** POST /api/v1/cfdi/{cfdiInvoice}/cancel */
    public function cancel(Request $request, CfdiInvoice $cfdiInvoice): JsonResponse
    {
        $data = $request->validate([
            'motivo' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::MOTIVOS_CANCELACION))],
            'folio_sustitucion' => ['nullable', 'string', 'uuid'],
        ]);
        $invoice = $this->service->cancel($cfdiInvoice, $data['motivo'], $data['folio_sustitucion'] ?? null);

        return $this->ok(new CfdiInvoiceResource($this->load($invoice)), 'Factura cancelada.');
    }

    /** POST /api/v1/cfdi/{cfdiInvoice}/payment — complemento de pago (REP). */
    public function payment(Request $request, CfdiInvoice $cfdiInvoice): JsonResponse
    {
        $data = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01'],
            'forma_pago' => ['required', 'string', 'in:'.implode(',', array_keys(CfdiCatalogs::FORMAS_PAGO))],
            'fecha_pago' => ['nullable', 'date', 'before_or_equal:today'],
            'num_operacion' => ['nullable', 'string', 'max:100'],
        ]);
        $rep = $this->service->registerPayment($cfdiInvoice, $data, $request->user()?->id);

        return $this->created(new CfdiInvoiceResource($this->load($rep)), "Complemento de pago {$rep->serie}-{$rep->folio} generado: pendiente de timbrar.");
    }

    /** POST /api/v1/cfdi/{cfdiInvoice}/retry-stamp */
    public function retryStamp(CfdiInvoice $cfdiInvoice): JsonResponse
    {
        $invoice = $this->service->retryStamp($cfdiInvoice);

        return $this->ok(new CfdiInvoiceResource($this->load($invoice)), $invoice->isTimbrada()
            ? "Factura timbrada: {$invoice->uuid}"
            : 'Sigue pendiente de timbrar: PAC no configurado.');
    }

    /** GET /api/v1/cfdi/{cfdiInvoice}/xml */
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

    /** GET /api/v1/cfdi/{cfdiInvoice}/pdf */
    public function downloadPdf(CfdiInvoice $cfdiInvoice)
    {
        $cfdiInvoice->load('items', 'payments.documents');
        $pdf = Pdf::loadView('cfdi.pdf', ['invoice' => $cfdiInvoice]);

        return $pdf->download("CFDI-{$cfdiInvoice->serie}{$cfdiInvoice->folio}.pdf");
    }

    private function load(CfdiInvoice $invoice): CfdiInvoice
    {
        return $invoice->load(['transaction:id,invoice,grand_total', 'customer:id,name', 'items', 'payments.documents']);
    }
}
