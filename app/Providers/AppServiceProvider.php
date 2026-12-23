<?php

namespace App\Providers;

use App\Support\ProductionSecurityBaseline;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        // Cookie `locale` ditulis plain oleh wizard (document.cookie); tanpa
        // pengecualian ini EncryptCookies menolaknya sebagai payload
        // encrypted dan SetLocale tidak pernah melihat pilihan bahasa user.
        // Static: middleware di-resolve ulang per request, instance tidak cukup.
        EncryptCookies::except(['locale']);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(env('API_RATE_LIMIT_PER_MINUTE', 120))
                ->by($request->user()?->id ?: $request->ip());
        });

        // Docs API solo autenticado (sin Try-It público).
        Gate::define('viewApiDocs', fn ($user = null) => $user !== null);

        $issues = ProductionSecurityBaseline::issues();

        if ($issues !== []) {
            Log::warning('La verificación de seguridad de producción falló.', [
                'issues' => $issues,
            ]);
        }
    }
}
