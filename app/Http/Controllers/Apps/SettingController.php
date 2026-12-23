<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SendWhatsappTestRequest;
use App\Http\Requests\Settings\UpdateCourierSettingsRequest;
use App\Http\Requests\Settings\UpdateLoyaltySettingsRequest;
use App\Http\Requests\Settings\UpdatePrinterSettingsRequest;
use App\Http\Requests\Settings\UpdateSalesTargetRequest;
use App\Http\Requests\Settings\UpdateStoreProfileRequest;
use App\Http\Requests\Settings\UpdateWhatsappSettingsRequest;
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
use App\Support\Appearance\Appearance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingController extends Controller
{
    public function __construct(
        protected readonly AuditLogService $auditLogService,
        protected readonly LoyaltyService $loyaltyService,
        protected readonly WhatsAppService $whatsAppService,
        protected readonly OutletAccessService $outletAccessService,
        protected readonly ImageUploadService $imageUploadService
    ) {}

    /**
     * Show the target settings page
     */
    public function target(SellerTargetService $targets)
    {
        // Meta mensual por vendedor, no global de tienda.
        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Target'), [
            'sellers' => $targets->progress(),
        ]);
    }

    /**
     * Update target settings
     */
    public function updateTarget(UpdateSalesTargetRequest $request)
    {
        $validated = $request->validated();

        $before = User::whereIn('id', collect($validated['targets'])->pluck('id'))
            ->pluck('monthly_sales_target', 'id')->all();
        foreach ($validated['targets'] as $target) {
            User::whereKey($target['id'])->update(['monthly_sales_target' => $target['monthly_sales_target']]);
        }
        $this->auditLogService->log(
            event: 'seller_target.updated',
            module: 'store_settings',
            auditable: ['target_label' => 'Metas mensuales por vendedor'],
            description: 'Metas mensuales por vendedor se actualizaron.',
            before: ['targets' => $before],
            after: ['targets' => collect($validated['targets'])->pluck('monthly_sales_target', 'id')->all()],
        );

        return back()->with('success', __('messages.commissions.targets_saved'));
    }

    /**
     * Store profile settings page
     */
    public function storeProfile()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());
        $settings = [
            'store_name' => Setting::getForOutlet('store_name', $outlet, ''),
            'store_logo' => Setting::getForOutlet('store_logo', $outlet, ''),
            'store_address' => Setting::getForOutlet('store_address', $outlet, ''),
            'store_phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'store_email' => Setting::getForOutlet('store_email', $outlet, ''),
            'store_website' => Setting::getForOutlet('store_website', $outlet, ''),
            'store_city' => Setting::getForOutlet('store_city', $outlet, ''),
            'store_npwp' => Setting::get('store_npwp', ''),
            'store_nib' => Setting::get('store_nib', ''),
            'tax_default_rate' => Setting::get('tax_default_rate', '16.00'),
            'brand_app_name' => Setting::get('brand_app_name', ''),
            'brand_primary_color' => Setting::get('brand_primary_color', '#0053E2'),
            'brand_accent_color' => Setting::get('brand_accent_color', '#FF7700'),
            'brand_icon' => Setting::get('brand_icon') ?: Setting::get('brand_favicon', ''),
            'brand_favicon' => Setting::get('brand_icon') ?: Setting::get('brand_favicon', ''),
            'brand_login_title' => Setting::get('brand_login_title', ''),
            'brand_login_subtitle' => Setting::get('brand_login_subtitle', ''),
            'brand_ticket_header' => Setting::get('brand_ticket_header', ''),
            'brand_ticket_footer' => Setting::get('brand_ticket_footer', ''),
        ];

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Store'), [
            'settings' => $settings,
        ]);
    }

    /**
     * Update store profile settings
     */
    public function updateStoreProfile(UpdateStoreProfileRequest $request)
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
        foreach (['brand_app_name', 'brand_primary_color', 'brand_accent_color', 'brand_login_title', 'brand_login_subtitle', 'brand_ticket_header', 'brand_ticket_footer'] as $brandKey) {
            Setting::set($brandKey, $validated[$brandKey] ?? null, 'Marca blanca');
        }
        $iconFile = $request->file('brand_icon') ?: $request->file('brand_favicon');
        if ($iconFile) {
            foreach (array_unique(array_filter([Setting::get('brand_icon'), Setting::get('brand_favicon')])) as $oldIcon) {
                Storage::disk('public')->delete($oldIcon);
            }
            // Icono y favicon son el mismo archivo; se conserva la
            // proporción y medida de origen, solo se convierte a WebP.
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

        return back()->with('success', 'Perfil de la tienda se actualizó correctamente');
    }

    public function printer(TicketFormatService $ticketFormats)
    {
        // Cada sucursal/caja define su formato de ticket: el editor
        // permite elegir sucursal (outlet_id) como en WhatsApp.
        $outlet = $this->resolveWhatsappOutlet(request());
        $outlets = $this->outletAccessService->accessibleOutlets(request()->user());

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Printer'), [
            'outlets' => $outlets->map(fn (Outlet $o) => $o->only(['id', 'code', 'name']))->values(),
            'selectedOutletId' => $outlet?->id,
            'settings' => [
                'outlet_id' => $outlet?->id,
                'printer_auto_print' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'printer_paper_size' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
                'printer_mode' => Setting::getForOutlet('printer_mode', $outlet, 'usb'),
                'printer_host' => Setting::getForOutlet('printer_host', $outlet),
                'printer_port' => (int) Setting::getForOutlet('printer_port', $outlet, 9100),
            ],
            'ticketFormats' => $ticketFormats->allForOutlet($outlet),
            'ticketStore' => [
                'name' => Setting::getForOutlet('store_name', $outlet, 'Tienda Médica Health Care'),
                'address' => Setting::getForOutlet('store_address', $outlet, ''),
                'phone' => Setting::getForOutlet('store_phone', $outlet, ''),
                'logo' => $ticketFormats->logoUrl($outlet),
                'branch' => $outlet?->name,
            ],
        ]);
    }

    public function updatePrinter(UpdatePrinterSettingsRequest $request, TicketFormatService $ticketFormats)
    {
        $outlet = $this->resolveWhatsappOutlet($request);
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

        return back()->with('success', 'Configuración de impresora se guardó.');
    }

    public function courier()
    {
        $outlet = $this->outletAccessService->activeOutlet(request());

        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Courier'), [
            'settings' => [
                'courier_name' => Setting::getForOutlet('courier_name', $outlet),
                'courier_default_fee' => (int) Setting::getForOutlet('courier_default_fee', $outlet, 0),
            ],
        ]);
    }

    public function updateCourier(UpdateCourierSettingsRequest $request)
    {
        $outlet = $this->outletAccessService->activeOutlet($request);
        $validated = $request->validated();

        Setting::setForOutlet('courier_name', $validated['courier_name'] ?? null, $outlet, 'Nombre del mensajero de entrega');
        Setting::setForOutlet('courier_default_fee', $validated['courier_default_fee'] ?? 0, $outlet, 'Costo de envío predeterminado para pedidos a domicilio');

        return back()->with('success', 'Configuración de mensajería se guardó.');
    }

    public function loyalty()
    {
        return Inertia::render(Appearance::page(request()->user(), 'Dashboard/Settings/Loyalty'), [
            'settings' => $this->loyaltyService->settingsPayload(),
        ]);
    }

    public function updateLoyalty(UpdateLoyaltySettingsRequest $request)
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

        return back()->with('success', 'Configuración de lealtad se guardó correctamente');
    }

    /**
     * WhatsApp por sucursal: cada sucursal configura su propia cuenta,
     * número y sesión. Sin sucursales se edita la cuenta global/respaldo.
     */
    public function whatsapp(Request $request)
    {
        $outlets = $this->outletAccessService->accessibleOutlets($request->user());
        $outlet = $this->resolveWhatsappOutlet($request);
        $account = $this->whatsAppService->accountFor($outlet);

        $waStatus = ['connected' => false, 'phone' => null, 'qr' => null, 'starting' => false];
        if ($account['service_url']) {
            $waStatus = $this->whatsAppService->status($outlet);
        }

        return Inertia::render(Appearance::page($request->user(), 'Dashboard/Settings/Whatsapp'), [
            'outlets' => $outlets->map(fn (Outlet $o) => [
                'id' => $o->id,
                'code' => $o->code,
                'name' => $o->name,
                'phone' => $o->phone,
                'is_sales_enabled' => (bool) $o->is_sales_enabled,
                'whatsapp' => $this->whatsappAccountPayload($o),
            ])->values(),
            'selectedOutletId' => $outlet?->id,
            'settings' => [
                'outlet_id' => $outlet?->id,
                'wa_service_url' => Setting::getForOutletOnly('wa_service_url', $outlet, ''),
                'wa_phone' => $account['phone'] ?? '',
                'wa_enabled' => $account['enabled'],
                'wa_auto_reminder' => $account['auto_reminder'],
                'wa_auto_invoice' => $account['auto_invoice'],
                'wa_auto_quotation' => $account['auto_quotation'],
                'wa_session_id' => $account['session_id'],
                'wa_configured' => $account['configured'],
                'wa_inherited_service_url' => $account['service_url'] ?? '',
            ],
            'waStatus' => $waStatus,
            'globalAccount' => $this->whatsappAccountPayload(null),
        ]);
    }

    public function updateWhatsapp(UpdateWhatsappSettingsRequest $request)
    {
        $outlet = $this->resolveWhatsappOutlet($request);
        $validated = $request->validated();
        $label = $outlet ? " de la sucursal {$outlet->name}" : ' global/respaldo';

        Setting::setForOutlet('wa_service_url', $validated['wa_service_url'] ?? '', $outlet, 'URL del servicio de WhatsApp'.$label);
        Setting::setForOutlet('wa_phone', WhatsAppService::normalizePhone($validated['wa_phone'] ?? null) ?? '', $outlet, 'Número de WhatsApp'.$label);
        Setting::setForOutlet('wa_enabled', ($validated['wa_enabled'] ?? false) ? '1' : '0', $outlet, 'WhatsApp activo'.$label);
        Setting::setForOutlet('wa_auto_reminder', ($validated['wa_auto_reminder'] ?? false) ? '1' : '0', $outlet, 'Recordatorios automáticos por WhatsApp'.$label);
        Setting::setForOutlet('wa_auto_invoice', ($validated['wa_auto_invoice'] ?? false) ? '1' : '0', $outlet, 'Ticket automático por WhatsApp'.$label);
        Setting::setForOutlet('wa_auto_quotation', ($validated['wa_auto_quotation'] ?? false) ? '1' : '0', $outlet, 'Cotización automática por WhatsApp'.$label);

        return back()->with('success', 'Configuración de WhatsApp'.$label.' se guardó.');
    }

    public function testWhatsapp(SendWhatsappTestRequest $request)
    {
        $outlet = $this->resolveWhatsappOutlet($request);

        $sent = $this->whatsAppService->send(
            $request->validated('target'),
            'Mensaje de prueba de Tienda Médica Health Care'.($outlet ? " — sucursal {$outlet->name}" : '').' — '.config('app.url'),
            $outlet
        );

        return response()->json(['status' => $sent, 'outlet_id' => $outlet?->id]);
    }

    public function startWhatsapp(Request $request)
    {
        $outlet = $this->resolveWhatsappOutlet($request);

        return response()->json($this->whatsAppService->start($outlet));
    }

    public function whatsappStatus(Request $request)
    {
        $outlet = $this->resolveWhatsappOutlet($request);

        return response()->json($this->whatsAppService->status($outlet));
    }

    public function disconnectWhatsapp(Request $request)
    {
        $outlet = $this->resolveWhatsappOutlet($request);
        $this->whatsAppService->disconnect($outlet);

        return response()->json(['status' => true, 'outlet_id' => $outlet?->id]);
    }

    /**
     * Sucursal pedida (outlet_id) si el usuario tiene acceso; si no pide,
     * la sucursal activa. Sin sucursales accesibles: cuenta global (null).
     */
    private function resolveWhatsappOutlet(Request $request): ?Outlet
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

    private function whatsappAccountPayload(?Outlet $outlet): array
    {
        $account = $this->whatsAppService->accountFor($outlet);

        return [
            'configured' => $account['configured'],
            'enabled' => $account['enabled'],
            'phone' => $account['phone'],
            'session_id' => $account['session_id'],
            'auto_invoice' => $account['auto_invoice'],
            'auto_reminder' => $account['auto_reminder'],
            'auto_quotation' => $account['auto_quotation'],
        ];
    }
}
