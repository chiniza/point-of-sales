<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\CrmCampaign\SaveCrmCampaignRequest;
use App\Models\CustomerCampaign;
use App\Models\CustomerCampaignLog;
use App\Models\Receivable;
use App\Models\Transaction;
use App\Queries\Crm\CrmCampaignQuery;
use App\Services\CrmAutomationService;
use App\Support\Appearance\Appearance;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CrmCampaignController extends Controller
{
    public function __construct(
        protected readonly CrmAutomationService $crmAutomationService,
        protected readonly CrmCampaignQuery $crmCampaignQuery
    ) {}

    public function index(Request $request)
    {
        $filters = [
            'type' => $request->input('type'),
            'status' => $request->input('status'),
        ];

        $outlet = $this->crmCampaignQuery->activeOutlet($request);
        $campaigns = CustomerCampaign::query()
            ->where(function ($query) use ($outlet) {
                $query->whereNull('outlet_id');
                if ($outlet) {
                    $query->orWhere('outlet_id', $outlet->id);
                }
            })
            ->with(['creator:id,name'])
            ->withCount('logs')
            ->when($filters['type'], fn ($query, $type) => $query->where('type', $type))
            ->withStatus($filters['status'])
            ->orderByDesc('created_at')
            ->paginate($this->perPage())->withQueryString()
            ->withQueryString();

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/CrmCampaigns/Index'), [
            'campaigns' => $campaigns,
            'filters' => $filters,
        ]);
    }

    public function create()
    {
        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/CrmCampaigns/Create'), [
            'campaign' => null,
            'audienceOptions' => $this->crmAutomationService->audienceOptions(),
        ]);
    }

    public function store(SaveCrmCampaignRequest $request)
    {
        $validated = $request->validated();
        $validated['outlet_id'] = $this->crmCampaignQuery->activeOutlet($request)?->id;
        $campaign = $this->crmAutomationService->createCampaign($validated, $request->user()->id);

        if (! $request->boolean('save_as_draft')) {
            $campaign = $this->crmAutomationService->processCampaign($campaign);
        }

        return redirect()
            ->route('crm-campaigns.show', $campaign)
            ->with('success', 'Campaña CRM se creó correctamente.');
    }

    public function show(CustomerCampaign $crmCampaign)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $crmCampaign), 404);

        $crmCampaign->load([
            'creator:id,name',
            'logs.customer:id,name,no_telp',
            'logs.transaction:id,invoice',
            'logs.receivable:id,invoice,due_date',
        ]);

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/CrmCampaigns/Show'), [
            'campaign' => $crmCampaign,
        ]);
    }

    public function edit(CustomerCampaign $crmCampaign)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $crmCampaign), 404);

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/CrmCampaigns/Edit'), [
            'campaign' => $crmCampaign,
            'audienceOptions' => $this->crmAutomationService->audienceOptions(),
        ]);
    }

    public function update(SaveCrmCampaignRequest $request, CustomerCampaign $crmCampaign)
    {
        $validated = $request->validated();
        $crmCampaign = $this->crmAutomationService->updateCampaign($crmCampaign, $validated);

        return redirect()
            ->route('crm-campaigns.show', $crmCampaign)
            ->with('success', 'Campaña CRM se actualizó correctamente.');
    }

    public function destroy(CustomerCampaign $crmCampaign)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $crmCampaign), 404);

        $crmCampaign->delete();

        return redirect()
            ->route('crm-campaigns.index')
            ->with('success', 'Campaña CRM se eliminó correctamente.');
    }

    public function process(CustomerCampaign $crmCampaign)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $crmCampaign), 404);

        $crmCampaign = $this->crmAutomationService->processCampaign($crmCampaign);

        return redirect()
            ->route('crm-campaigns.show', $crmCampaign)
            ->with('success', 'La campaña se procesó correctamente para la audiencia.');
    }

    public function cancel(CustomerCampaign $crmCampaign)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $crmCampaign), 404);

        $crmCampaign = $this->crmAutomationService->cancelCampaign($crmCampaign);

        return redirect()
            ->route('crm-campaigns.show', $crmCampaign)
            ->with('success', 'Campaña se canceló.');
    }

    public function markLogSent(CustomerCampaignLog $log)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $log->campaign), 404);

        $this->crmAutomationService->markLog($log, CustomerCampaignLog::STATUS_SENT);

        return back()->with('success', 'Registro de la campaña marcado como enviado.');
    }

    public function markLogSkipped(CustomerCampaignLog $log)
    {
        abort_unless($this->crmCampaignQuery->canUse(request()->user(), $log->campaign), 404);

        $this->crmAutomationService->markLog($log, CustomerCampaignLog::STATUS_SKIPPED);

        return back()->with('success', 'Registro de la campaña omitido.');
    }

    public function shareTransaction(Transaction $transaction, Request $request)
    {
        abort_unless(
            $this->crmCampaignQuery->canUseWarehouse($request->user(), $transaction->warehouse),
            404
        );

        $campaign = $this->crmAutomationService->createInvoiceShareCampaignForTransaction($transaction, $request->user()->id);

        return redirect()
            ->route('crm-campaigns.show', $campaign)
            ->with('success', 'Campaña para compartir la remisión de la transacción se creó correctamente.');
    }

    public function shareReceivable(Receivable $receivable, Request $request)
    {
        abort_unless(
            $this->crmCampaignQuery->canUseWarehouse($request->user(), $receivable->transaction?->warehouse),
            404
        );

        $campaign = $this->crmAutomationService->createInvoiceShareCampaignForReceivable($receivable, $request->user()->id);

        return redirect()
            ->route('crm-campaigns.show', $campaign)
            ->with('success', 'Campaña para compartir la cuenta por cobrar se creó correctamente.');
    }
}
