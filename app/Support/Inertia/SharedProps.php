<?php

namespace App\Support\Inertia;

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashierShiftService;
use App\Services\OutletAccessService;
use App\Services\PayableAgingService;
use App\Services\ReceivableService;
use App\Services\TicketFormatService;
use App\Support\Appearance\Appearance;
use App\Support\ProductionSecurityBaseline;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SharedProps
{
    public function __construct(
        private OutletAccessService $outletAccess,
        private CashierShiftService $cashierShiftService,
        private PayableAgingService $payableAgingService,
        private ReceivableService $receivableService,
    ) {}

    public function share(Request $request): array
    {
        $user = $request->user();
        $warehouseIds = $user ? $this->outletAccess->warehousesFor($user)->pluck('id') : collect();
        $availableOutlets = $user ? $this->outletAccess->accessibleOutlets($user) : collect();
        $outletIds = $availableOutlets->pluck('id');
        $includeLegacy = $user && Outlet::active()->count() <= 1;
        $activeShift = $user ? $this->activeShift($user) : null;
        $activeOutlet = $user ? $this->outletAccess->activeOutlet($request) : null;
        $storeOutlet = $activeShift?->warehouse?->outlet ?? $activeOutlet;

        return [
            'auth' => $this->auth($user, $activeShift, $activeOutlet, $availableOutlets),
            'appearance' => Appearance::for($user),
            'features' => collect(config('features'))->map(fn ($v) => (bool) $v)->all(),
            'appearanceThemes' => Appearance::presets('themes'),
            'locale' => $this->locale(),
            'lowStockNotifications' => $user ? $this->lowStockNotifications($user, $warehouseIds, $includeLegacy) : [],
            'expiringBatchNotifications' => $user ? $this->expiringBatchNotifications($warehouseIds) : [],
            'receivableNotifications' => $user ? $this->receivableNotifications($warehouseIds) : [],
            'payableNotifications' => $user ? $this->payableNotifications($warehouseIds) : [],
            'payableAgingSummary' => $user ? $this->payableAgingService->getAgingSummary($warehouseIds) : null,
            'receivableAgingSummary' => $user ? $this->receivableService->getAgingSummary($warehouseIds) : null,
            'activeCashierShift' => $this->activeCashierShift($activeShift),
            'storeProfile' => $this->storeProfile($storeOutlet),
            'printerSettings' => $this->printerSettings($storeOutlet, $activeShift?->cashRegister),
            'courierSettings' => $this->courierSettings($storeOutlet),
            'pendingApprovalCount' => $user ? $this->pendingApprovalCount($user, $warehouseIds, $includeLegacy) : 0,
            'appVersion' => config('app.version'),
            'security' => $this->security($request),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'magicLoginUrl' => $request->session()->get('magicLoginUrl'),
            ],
        ];
    }

    private function auth(?User $user, ?CashierShift $activeShift, ?Outlet $activeOutlet, Collection $availableOutlets): array
    {
        return [
            'user' => $user,
            'permissions' => $user ? $user->getPermissions() : [],
            'super' => $user ? $user->isSuperAdmin() : false,
            'completedTours' => $user?->completed_tours ?? [],
            'currentOutlet' => $activeOutlet?->only(['id', 'code', 'name']),
            'outlets' => $availableOutlets->map(fn (Outlet $outlet) => $outlet->only(['id', 'code', 'name']))->values(),
            'outletLocked' => (bool) $activeShift,
        ];
    }

    private function locale(): array
    {
        return [
            'current' => app()->getLocale(),
            'available' => ['es', 'en'],
            'names' => [
                'es' => 'Español',
                'en' => 'English',
            ],
        ];
    }

    private function activeShift(User $user): ?CashierShift
    {
        return CashierShift::query()
            ->with('user:id,name', 'warehouse:id,code,name,outlet_id', 'warehouse.outlet', 'cashRegister:id,code,name,paper_size,warehouse_id,printer_name,printer_mode,printer_host,printer_port')
            ->open()
            ->where('user_id', $user->id)
            ->latest('opened_at')
            ->first();
    }

    private function activeCashierShift(?CashierShift $activeShift): ?array
    {
        return $activeShift
            ? $this->cashierShiftService->summarizeForDisplay($activeShift)
            : null;
    }

    private function lowStockNotifications(User $user, Collection $warehouseIds, bool $includeLegacy): Collection
    {
        $userId = $user->id;

        return Product::query()
            ->leftJoinSub(
                DB::table('product_warehouse')
                    ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                    ->whereIn('warehouse_id', $warehouseIds)
                    ->groupBy('product_id'),
                'warehouse_totals',
                fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
            )
            ->where('min_stock', '>', 0)
            ->where('products.track_stock', true)
            ->where(function ($query) use ($includeLegacy) {
                $query->whereColumn('warehouse_totals.warehouse_stock', '<=', 'min_stock');
                if ($includeLegacy) {
                    $query->orWhere(function ($legacy) {
                        $legacy->whereNull('warehouse_totals.warehouse_stock')
                            ->whereColumn('stock', '<=', 'min_stock');
                    });
                }
            })
            ->whereNotExists(function ($query) use ($userId) {
                $query->selectRaw('1')
                    ->from('product_notification_reads as pr')
                    ->whereColumn('pr.product_id', 'products.id')
                    ->where('pr.user_id', $userId)
                    ->whereColumn('pr.updated_at', '>=', 'products.updated_at');
            })
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get(['products.id', 'title', DB::raw('COALESCE(warehouse_totals.warehouse_stock, products.stock) as warehouse_stock'), 'updated_at'])
            ->map(function ($product) {
                return [
                    'id' => $product->id,
                    'title' => $product->title,
                    'stock' => (int) $product->warehouse_stock,
                    'time' => optional($product->updated_at)->diffForHumans(),
                ];
            });
    }

    private function expiringBatchNotifications(Collection $warehouseIds): Collection
    {
        return ProductBatch::with('product:id,title')
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('stock', '>', 0)
            ->whereNotNull('expired_at')
            ->whereBetween('expired_at', [now(), now()->addDays(30)])
            ->orderBy('expired_at')
            ->limit(10)
            ->get()
            ->map(function ($batch) {
                return [
                    'id' => $batch->id,
                    'title' => $batch->product?->title,
                    'batch_number' => $batch->batch_number,
                    'stock' => (int) $batch->stock,
                    'time' => optional($batch->expired_at)->diffForHumans(),
                ];
            });
    }

    private function receivableNotifications(Collection $warehouseIds): Collection
    {
        return $this->receivableService->scopeQuery(Receivable::query(), $warehouseIds)
            ->whereNot('status', 'paid')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', now()->addDays(3))
            ->orderBy('due_date')
            ->limit(5)
            ->get(['id', 'invoice', 'customer_id', 'due_date', 'total', 'paid', 'status'])
            ->map(function ($item) {
                $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                return [
                    'id' => $item->id,
                    'title' => "Cuenta por cobrar: {$item->invoice}",
                    'subtitle' => 'Saldo: $'.number_format($remaining, 0, '.', ','),
                    'time' => optional($item->due_date)->diffForHumans(),
                    'status' => $item->status?->value,
                    'aging_bucket' => $item->aging_bucket,
                ];
            });
    }

    private function payableNotifications(Collection $warehouseIds): Collection
    {
        return $this->payableAgingService->scopeQuery(Payable::query(), $warehouseIds)
            ->whereNot('status', 'paid')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', now()->addDays(3))
            ->orderBy('due_date')
            ->limit(5)
            ->get(['id', 'document_number', 'due_date', 'total', 'paid', 'status'])
            ->map(function ($item) {
                $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                return [
                    'id' => $item->id,
                    'title' => "Cuenta por pagar: {$item->document_number}",
                    'subtitle' => 'Saldo: $'.number_format($remaining, 0, '.', ','),
                    'time' => optional($item->due_date)->diffForHumans(),
                    'status' => $item->status?->value,
                    'aging_bucket' => $item->aging_bucket,
                ];
            });
    }

    private function pendingApprovalCount(User $user, Collection $warehouseIds, bool $includeLegacy): int
    {
        if (! $user->can('discounts-approve')) {
            return 0;
        }

        $key = sprintf(
            'inertia:pending-approval:%d:%s:%d',
            $user->id,
            $this->outletKey($warehouseIds),
            $includeLegacy ? 1 : 0
        );

        return $this->remember($key, function () use ($warehouseIds, $includeLegacy) {
            return Transaction::query()
                ->where('discount_approval_status', 'pending')
                ->where(function ($query) use ($warehouseIds, $includeLegacy) {
                    if ($warehouseIds->isEmpty()) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereIn('warehouse_id', $warehouseIds);
                        if ($includeLegacy) {
                            $query->orWhereNull('warehouse_id');
                        }
                    }
                })
                ->count();
        });
    }

    private function storeProfile(?Outlet $outlet): array
    {
        $storeProfile = [
            'name' => config('app.name', 'Tienda'),
            'logo' => null,
            'address' => '',
            'phone' => '',
            'email' => '',
            'website' => '',
            'city' => '',
        ];

        if (! Schema::hasTable('settings')) {
            return $storeProfile;
        }

        $asset = fn ($path) => $path && ! str_starts_with($path, 'http') && ! str_starts_with($path, '/storage')
            ? asset('storage/'.ltrim($path, '/'))
            : $path;
        $logo = $asset(Setting::getForOutlet('store_logo', $outlet));
        $icon = $asset(Setting::get('brand_icon') ?: Setting::get('brand_favicon'));

        return [
            'name' => Setting::get('brand_app_name') ?: Setting::getForOutlet('store_name', $outlet, config('app.name', 'Tienda')),
            'logo' => $logo,
            'icon' => $icon,
            'address' => Setting::getForOutlet('store_address', $outlet, ''),
            'phone' => Setting::getForOutlet('store_phone', $outlet, ''),
            'email' => Setting::getForOutlet('store_email', $outlet, ''),
            'website' => Setting::getForOutlet('store_website', $outlet, ''),
            'city' => Setting::getForOutlet('store_city', $outlet, ''),
            'primaryColor' => Setting::get('brand_primary_color', '#0053E2'),
            'accentColor' => Setting::get('brand_accent_color', '#FF7700'),
            'favicon' => $icon,
            'loginTitle' => Setting::get('brand_login_title', ''),
            'loginSubtitle' => Setting::get('brand_login_subtitle', ''),
            'ticketHeader' => Setting::get('brand_ticket_header', ''),
            'ticketFooter' => Setting::get('brand_ticket_footer', ''),
        ];
    }

    private function printerSettings(?Outlet $outlet, ?\App\Models\CashRegister $register = null): array
    {
        if (! Schema::hasTable('settings')) {
            return [
                'autoPrint' => false,
                'paperSize' => '80mm',
                'mode' => 'usb',
                'host' => null,
                'port' => 9100,
            ];
        }

        $ticketFormats = app(TicketFormatService::class)->allForOutlet($outlet);
        // Con turno abierto manda la caja del turno: su papel 58/80 y,
        // si los trae, su modo/host/puerto de impresora.
        $effectiveFormat = app(TicketFormatService::class)->forRegister($outlet, $register);

        return [
            'autoPrint' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
            'paperSize' => $effectiveFormat['paper_size'],
            'mode' => $register?->printer_mode ?: Setting::getForOutlet('printer_mode', $outlet, 'usb'),
            'host' => $register?->printer_host ?: Setting::getForOutlet('printer_host', $outlet),
            'port' => (int) ($register?->printer_port ?: Setting::getForOutlet('printer_port', $outlet, 9100)),
            'outletId' => $outlet?->id,
            'outletName' => $outlet?->name,
            'cashRegister' => $register ? [
                'id' => $register->id,
                'code' => $register->code,
                'name' => $register->name,
                'paper_size' => (int) $register->paper_size,
                'printer_name' => $register->printer_name,
            ] : null,
            // El navegador resuelve el perfil de SU caja (localStorage);
            // con caja de turno, ticketFormat ya trae su papel.
            'ticketFormat' => $effectiveFormat,
            'ticketFormats' => $ticketFormats,
        ];
    }

    private function courierSettings(?Outlet $outlet): array
    {
        if (! Schema::hasTable('settings')) {
            return [
                'name' => null,
                'defaultFee' => 0,
            ];
        }

        return [
            'name' => Setting::getForOutlet('courier_name', $outlet),
            'defaultFee' => (int) Setting::getForOutlet('courier_default_fee', $outlet, 0),
        ];
    }

    private function security(Request $request): array
    {
        $securityWarnings = [];
        $stepUpFreshUntil = null;

        if ($request->user()) {
            $securityWarnings = ProductionSecurityBaseline::issues();

            $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
            if ($confirmedAt > 0) {
                $stepUpFreshUntil = now()
                    ->setTimestamp($confirmedAt + (int) config('auth.password_timeout', 900))
                    ->toISOString();
            }
        }

        return [
            'warnings' => $securityWarnings,
            'publicRegistrationEnabled' => config('security.auth.public_registration'),
            'stepUpFreshUntil' => $stepUpFreshUntil,
        ];
    }

    private function remember(string $key, Closure $callback): mixed
    {
        if (app()->environment('testing')) {
            return $callback();
        }

        return Cache::remember($key, 60, $callback);
    }

    private function outletKey(Collection $ids): string
    {
        return $ids->map(fn ($id) => (int) $id)->sort()->implode(',');
    }
}
