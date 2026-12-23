<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SendWhatsappTestRequest;
use App\Http\Requests\Settings\UpdateLoyaltySettingsRequest;
use App\Http\Requests\Settings\UpdatePrinterSettingsRequest;
use App\Http\Requests\Settings\UpdateStoreProfileRequest;
use App\Http\Requests\Settings\UpdateWhatsappSettingsRequest;
use App\Http\Traits\ApiResponder;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\ImageUploadService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\SellerTargetService;
use App\Services\TicketFormatService;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SettingController extends Controller
{
    use ApiResponder;

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly LoyaltyService $loyaltyService,
        private readonly WhatsAppService $whatsAppService,
        private readonly OutletAccessService $outletAccessService,
        private readonly SellerTargetService $sellerTargets,
        private readonly ImageUploadService $imageUploadService,
    ) {}

    /**
     * GET /api/v1/settings/target?month=YYYY-MM
     * Metas mensuales por vendedor con avance del mes (ventas con IVA incluido, sin envío; meta tal cual configurada).
     * settings.monthly_sales_target se conserva por compatibilidad (meta global legacy).
     */
    public function showTarget(Request $request): JsonResponse
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $request->filled('month')
            ? Carbon::createFromFormat('Y-m', $request->input('month'))->startOfMonth()
            : now();
        $outlet = $this->outletAccessService->activeOutlet($request);

        return $this->ok([
            'month' => $month->format('Y-m'),
            'sellers' => $this->sellerTargets->progress($month),
            'settings' => [
                'monthly_sales_target' => Setting::getForOutlet('monthly_sales_target', $outlet, 0),
            ],
        ]);
    }

    /**
     * POST /api/v1/settings/target
     * Metas por vendedor: {targets: [{id, monthly_sales_target}]}.
     * También acepta el formato legacy {monthly_sales_target} (meta global).
     */
    public function updateTarget(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'targets' => ['required_without:monthly_sales_target', 'array'],
            'targets.*.id' => ['required', 'exists:users,id'],
            'targets.*.monthly_sales_target' => ['required', 'numeric', 'min:0'],
            'monthly_sales_target' => ['required_without:targets', 'numeric', 'min:0'],
        ]);

        $before = [
            'targets' => ! empty($validated['targets'])
                ? User::whereIn('id', collect($validated['targets'])->pluck('id'))
                    ->pluck('monthly_sales_target', 'id')->all()
                : [],
            'monthly_sales_target' => Setting::getForOutlet(
                'monthly_sales_target',
                $this->outletAccessService->activeOutlet($request),
                0
            ),
        ];
        if (! empty($validated['targets'])) {
            foreach ($validated['targets'] as $target) {
                User::whereKey($target['id'])->update(['monthly_sales_target' => $target['monthly_sales_target']]);
            }
        }
        if (isset($validated['monthly_sales_target'])) {
            Setting::setForOutlet(
                'monthly_sales_target',
                $validated['monthly_sales_target'],
                $this->outletAccessService->activeOutlet($request),
                'Meta de ventas mensual'
            );
        }
        $this->auditLogService->log(
            event: 'seller_target.updated',
            module: 'store_settings',
            auditable: ['target_label' => 'Metas mensuales por vendedor'],
            description: 'Metas mensuales por vendedor se actualizaron.',
            before: $before,
            after: [
                'targets' => ! empty($validated['targets'])
                    ? collect($validated['targets'])->pluck('monthly_sales_target', 'id')->all()
                    : [],
                'monthly_sales_target' => $validated['monthly_sales_target'] ?? $before['monthly_sales_target'],
            ],
        );

        return $this->showTarget($request);
    }

    /**
     * GET /api/v1/settings/store
     */
    public function storeProfile(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return $this->ok([
            'settings' => [
                'store_name' => Setting::getForOutlet('store_name', $outlet, ''),
                'store_logo' => Setting::getForOutlet('store_logo', $outlet, ''),
                'brand_icon' => Setting::get('brand_icon') ?: Setting::get('brand_favicon', ''),
                'brand_favicon' => Setting::get('brand_icon') ?: Setting::get('brand_favicon', ''),
                'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
                'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
                'store_email' => Setting::getForOutlet('store_email', $outlet, ''),
                'store_website' => Setting::getForOutlet('store_website', $outlet, ''),
                'store_city' => Setting::getForOutlet('store_city', $outlet, ''),
                'store_npwp' => Setting::get('store_npwp', ''),
                'store_nib' => Setting::get('store_nib', ''),
                'tax_default_rate' => Setting::get('tax_default_rate', '16.00'),
            ],
        ]);
    }

    /**
     * POST /api/v1/settings/store
     */
    public function updateStoreProfile(UpdateStoreProfileRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        $before = [
            'store_name' => Setting::getForOutlet('store_name', $outlet, ''),
            'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
            'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'store_email' => Setting::getForOutlet('store_email', $outlet, ''),
            'store_website' => Setting::getForOutlet('store_website', $outlet, ''),
            'store_city' => Setting::getForOutlet('store_city', $outlet, ''),
            'store_logo_changed' => false,
        ];

        $logoPath = Setting::getForOutlet('store_logo', $outlet);
        $logoChanged = false;

        if ($request->file('store_logo')) { try { $newLogo=$this->imageUploadService->store($request->file('store_logo'),'store',PHP_INT_MAX); } catch (\DomainException $e) { throw \Illuminate\Validation\ValidationException::withMessages(['store_logo'=>'Logo no aceptado: sube PNG/JPG/WebP válido. Tu logo anterior se conservó.']); } if($logoPath && $logoPath!==$newLogo) Storage::disk('public')->delete($logoPath); $logoPath=$newLogo;
            $logoChanged = true;
        }

        Setting::setForOutlet('store_name', $validated['store_name'], $outlet, 'Nombre de la tienda');
        Setting::setForOutlet('store_address', $validated['store_address'], $outlet, 'Dirección de la tienda');
        Setting::setForOutlet('store_phone', $validated['store_phone'] ?? null, $outlet, 'Teléfono de la tienda');
        Setting::setForOutlet('store_email', $validated['store_email'] ?? null, $outlet, 'Correo de la tienda');
        Setting::setForOutlet('store_website', $validated['store_website'] ?? null, $outlet, 'Sitio web de la tienda');
        Setting::setForOutlet('store_city', $validated['store_city'] ?? null, $outlet, 'Ciudad/municipio de la tienda');
        Setting::setForOutlet('store_logo', $logoPath, $outlet, 'Logotipo de la tienda');
        Setting::set('store_npwp', $validated['store_npwp'] ?? null, 'RFC de la tienda');
        Setting::set('store_nib', $validated['store_nib'] ?? null, 'Registro empresarial de la tienda');
        Setting::set('tax_default_rate', $validated['tax_default_rate'] ?? null, 'Tasa de IVA por defecto (%)');
        $iconFile = $request->file('brand_icon') ?: $request->file('brand_favicon');
        if ($iconFile) {
            foreach (array_unique(array_filter([Setting::get('brand_icon'), Setting::get('brand_favicon')])) as $oldIcon) {
                Storage::disk('public')->delete($oldIcon);
            }
            $iconPath = $this->imageUploadService->store($iconFile, 'brand', PHP_INT_MAX);
            Setting::set('brand_icon', $iconPath, 'Icono de marca');
            Setting::set('brand_favicon', $iconPath, 'Favicon');
        }

        $this->auditLogService->log(
            event: 'store.setting.updated',
            module: 'store_settings',
            auditable: ['target_label' => 'Perfil de la tienda'],
            description: 'Perfil de la tienda se actualizó.',
            before: $before,
            after: [
                'store_name' => $validated['store_name'],
                'store_address' => $validated['store_address'],
                'store_phone' => $validated['store_phone'] ?? null,
                'store_email' => $validated['store_email'] ?? null,
                'store_website' => $validated['store_website'] ?? null,
                'store_city' => $validated['store_city'] ?? null,
                'store_logo_changed' => $logoChanged,
                'store_npwp' => ($validated['store_npwp'] ?? null) ? '***' : null,
                'tax_default_rate' => $validated['tax_default_rate'] ?? null,
            ],
        );

        return $this->ok(['message' => 'Perfil de la tienda se actualizó correctamente']);
    }

    /**
     * GET /api/v1/settings/printer
     */
    public function showPrinter(Request $request, TicketFormatService $ticketFormats): JsonResponse
    {
        $outlet = $this->resolvePrinterOutlet($request);

        return $this->ok([
            'settings' => [
                'outlet_id' => $outlet?->id,
                'printer_auto_print' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'printer_paper_size' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
                'printer_mode' => Setting::getForOutlet('printer_mode', $outlet, 'usb'),
                'printer_host' => Setting::getForOutlet('printer_host', $outlet),
                'printer_port' => (int) Setting::getForOutlet('printer_port', $outlet, 9100),
                // Formato efectivo (caja pedida o predeterminado) y todos
                // los perfiles de la sucursal para el editor.
                'ticket_format' => $ticketFormats->forOutlet($outlet, $request->query('caja')),
                'ticket_formats' => $ticketFormats->allForOutlet($outlet),
            ],
        ]);
    }

    /** Sucursal pedida (outlet_id) si el usuario tiene acceso; si no, la activa. */
    private function resolvePrinterOutlet(Request $request): ?Outlet
    {
        $outletId = $request->input('outlet_id');
        if ($outletId) {
            $outlet = $this->outletAccessService->accessibleOutlets($request->user())
                ->firstWhere('id', (int) $outletId);
            abort_unless($outlet, 403, 'No tienes acceso a esa sucursal.');

            return $outlet;
        }

        return $this->outletAccessService->activeOutlet($request);
    }

    /**
     * POST /api/v1/settings/printer
     */
    public function updatePrinter(UpdatePrinterSettingsRequest $request, TicketFormatService $ticketFormats): JsonResponse
    {
        $outlet = $this->resolvePrinterOutlet($request);
        $validated = $request->validated();

        if (! empty($validated['ticket_format'])) {
            $ticketFormats->saveForOutlet($outlet, $validated['caja'] ?? null, $validated['ticket_format']);
        }

        if (! empty($validated['printer_mode'])) {
            Setting::setForOutlet('printer_auto_print', ! empty($validated['printer_auto_print']) ? '1' : '0', $outlet, 'Impresión automática del ticket después de la transacción');
            Setting::setForOutlet('printer_paper_size', $validated['printer_paper_size'], $outlet, 'Tamaño de papel de la impresora térmica');
            Setting::setForOutlet('printer_mode', $validated['printer_mode'], $outlet, 'Modo de impresora: USB (WebUSB) o red (TCP/IP)');

            if ($validated['printer_mode'] === 'network') {
                Setting::setForOutlet('printer_host', $validated['printer_host'], $outlet, 'Host/IP de la impresora de red');
                Setting::setForOutlet('printer_port', $validated['printer_port'] ?? 9100, $outlet, 'Puerto de la impresora de red (predeterminado: 9100)');
            }
        }

        return $this->ok(['settings' => [
            'outlet_id' => $outlet?->id,
            'printer_auto_print' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
            'printer_paper_size' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
            'printer_mode' => Setting::getForOutlet('printer_mode', $outlet, 'usb'),
            'printer_host' => Setting::getForOutlet('printer_host', $outlet),
            'printer_port' => (int) Setting::getForOutlet('printer_port', $outlet, 9100),
            'ticket_format' => $ticketFormats->forOutlet($outlet, $validated['caja'] ?? null),
            'ticket_formats' => $ticketFormats->allForOutlet($outlet),
        ]]);
    }

    /**
     * GET /api/v1/settings/loyalty
     */
    public function showLoyalty(): JsonResponse
    {
        return $this->ok([
            'settings' => $this->loyaltyService->settingsPayload(),
        ]);
    }

    /**
     * POST /api/v1/settings/loyalty
     */
    public function updateLoyalty(UpdateLoyaltySettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $orderedThresholds = [
            'regular' => (int) $validated['tiers']['regular'],
            'silver' => (int) $validated['tiers']['silver'],
            'gold' => (int) $validated['tiers']['gold'],
            'platinum' => (int) $validated['tiers']['platinum'],
        ];

        $before = $this->loyaltyService->settingsPayload();
        $this->loyaltyService->updateSettings([
            ...$validated,
            'tiers' => $orderedThresholds,
        ]);
        $this->loyaltyService->syncAllMemberTiers();

        $this->auditLogService->log(
            event: 'loyalty.setting.updated',
            module: 'loyalty_settings',
            auditable: ['target_label' => 'Configuración de lealtad'],
            description: 'Configuración de lealtad se actualizó.',
            before: $before,
            after: $this->loyaltyService->settingsPayload()
        );

        return $this->ok(['settings' => $this->loyaltyService->settingsPayload()]);
    }

    /**
     * GET /api/v1/settings/whatsapp
     */
    public function showWhatsapp(): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $waStatus = ['connected' => false, 'phone' => null, 'qr' => null];
        if (Setting::getForOutlet('wa_service_url', $outlet)) {
            try {
                $waStatus = $this->whatsAppService->status($outlet);
            } catch (\Exception $e) {
                $waStatus['error'] = $e->getMessage();
            }
        }

        return $this->ok([
            'settings' => [
                'wa_service_url' => Setting::getForOutlet('wa_service_url', $outlet, ''),
                'wa_enabled' => Setting::getBoolForOutlet('wa_enabled', $outlet, false),
                'wa_auto_reminder' => Setting::getBoolForOutlet('wa_auto_reminder', $outlet, false),
                'wa_auto_invoice' => Setting::getBoolForOutlet('wa_auto_invoice', $outlet, false),
            ],
            'wa_status' => $waStatus,
        ]);
    }

    /**
     * POST /api/v1/settings/whatsapp
     */
    public function updateWhatsapp(UpdateWhatsappSettingsRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        Setting::setForOutlet('wa_service_url', $validated['wa_service_url'] ?? '', $outlet, 'URL del servicio de WhatsApp');
        Setting::setForOutlet('wa_enabled', ($validated['wa_enabled'] ?? false) ? '1' : '0', $outlet, 'Pasarela de WhatsApp activa');
        Setting::setForOutlet('wa_auto_reminder', ($validated['wa_auto_reminder'] ?? false) ? '1' : '0', $outlet, 'Envío automático de recordatorio por WhatsApp');
        Setting::setForOutlet('wa_auto_invoice', ($validated['wa_auto_invoice'] ?? false) ? '1' : '0', $outlet, 'Envío automático de remisión por WhatsApp');

        return $this->ok(['message' => 'Configuración de WhatsApp se guardó.']);
    }

    /**
     * POST /api/v1/settings/whatsapp/test
     */
    public function testWhatsapp(SendWhatsappTestRequest $request): JsonResponse
    {
        $outlet = $this->outletAccessService->activeOutlet($request);

        $sent = $this->whatsAppService->send(
            $request->validated('target'),
            'Mensaje de prueba de Point of Sales — '.config('app.url'),
            $outlet
        );

        return $this->ok(['status' => $sent]);
    }

    /**
     * POST /api/v1/settings/whatsapp/start
     */
    public function startWhatsapp(Request $request): JsonResponse
    {
        $result = $this->whatsAppService->start($this->outletAccessService->activeOutlet($request));

        return $this->ok($result);
    }

    /**
     * GET /api/v1/settings/whatsapp/status
     */
    public function whatsappStatus(Request $request): JsonResponse
    {
        $status = $this->whatsAppService->status($this->outletAccessService->activeOutlet($request));

        return $this->ok($status);
    }

    /**
     * POST /api/v1/settings/whatsapp/disconnect
     */
    public function disconnectWhatsapp(Request $request): JsonResponse
    {
        $this->whatsAppService->disconnect($this->outletAccessService->activeOutlet($request));

        return $this->ok(['status' => true]);
    }
}
