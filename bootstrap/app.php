<?php

use App\Http\Middleware\EnforceAbsoluteSessionLifetime;
use App\Http\Middleware\EnsureActiveCashierShift;
use App\Http\Middleware\EnsureApiStepUp;
use App\Http\Middleware\EnsureBotGuard;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureNotInstalled;
use App\Http\Middleware\EnsurePublicRegistrationEnabled;
use App\Http\Middleware\EnsureRecentPasswordConfirmation;
use App\Http\Middleware\EnsureSetupGate;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecureHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Detrás de Traefik (Dokploy) el TLS termina en el proxy y a nginx
        // llega HTTP con X-Forwarded-Proto: https. Sin confiar en ese proxy,
        // Laravel genera assets/Ziggy en http:// y el navegador los bloquea
        // por mixed content en la página https (setup/login en blanco).
        // Solo se confía en rangos privados/loopback (red Docker); se puede
        // ajustar con TRUSTED_PROXIES (lista CIDR separada por comas o '*').
        $trustedProxies = env('TRUSTED_PROXIES', '127.0.0.1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16');
        $middleware->trustProxies(at: $trustedProxies === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $trustedProxies)))));

        $middleware->web(append: [
            SetLocale::class,
            SecureHeaders::class,
            EnforceAbsoluteSessionLifetime::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Beacon error klien tidak bisa mengirim CSRF token (sendBeacon/fetch keepalive).
        $middleware->validateCsrfTokens(except: ['client-errors']);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'active_shift' => EnsureActiveCashierShift::class,
            'registration.enabled' => EnsurePublicRegistrationEnabled::class,
            'bot.guard' => EnsureBotGuard::class,
            'setup.notinstalled' => EnsureNotInstalled::class,
            'setup.gate' => EnsureSetupGate::class,
            'step_up' => EnsureRecentPasswordConfirmation::class,
            'api_step_up' => EnsureApiStepUp::class,
            'abilities' => CheckAbilities::class,
            'feature' => EnsureFeatureEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($exception instanceof ValidationException) {
                if ($request->expectsJson() || $request->is('api/*')) {
                    $first = collect($exception->errors())->flatten()->first();
                    return response()->json(['success'=>false,'code'=>'validation_failed','message'=>$first ?: 'Revisa los datos capturados. No se guardó ningún cambio.','errors'=>$exception->errors()], 422);
                }
                return null;
            }

            // Authenticated token lacks a required ability → 403, not 401/500.
            if ($exception instanceof MissingAbilityException) {
                return response()->json([
                    'success'=>false,'code'=>'forbidden','message' => 'Tu usuario/token no tiene permiso para esta acción. No se hizo ningún cambio.',
                ], Response::HTTP_FORBIDDEN);
            }

            // Session expired / not logged in → redirect to login (bukan 500)
            // But for JSON/API requests, return 401 JSON instead.
            if ($exception instanceof AuthenticationException) {
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'success'=>false,'code'=>'unauthenticated','message' => 'Tu sesión expiró o no iniciaste sesión. Vuelve a entrar; no se guardó el cambio.',
                    ], Response::HTTP_UNAUTHORIZED);
                }

                return redirect()->guest(route('login'));
            }

            $status = match (true) {
                $exception instanceof UnauthorizedException => Response::HTTP_FORBIDDEN,
                $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
                default => Response::HTTP_INTERNAL_SERVER_ERROR,
            };

            if ($request->expectsJson()) {
                $message = match($status) {
                    403 => 'No tienes permiso para esta acción. No se hizo ningún cambio.',
                    404 => 'No se encontró lo solicitado. Revisa el folio/código; no se hizo ningún cambio.',
                    419 => 'La sesión/página expiró. Recarga e inténtalo otra vez; no se guardó el cambio.',
                    429 => 'Demasiados intentos. Espera un momento y reintenta.',
                    default => $status >= 500 ? 'Falló el servidor y no podemos confirmar si se guardó. Verifica el folio/saldo antes de reintentar para no duplicar.' : ($exception->getMessage() ?: 'No se pudo completar la acción.'),
                };
                return response()->json(['success'=>false,'code'=>'http_'.$status,'message'=>$message], $status);
            }

            if (! in_array($status, [
                Response::HTTP_UNAUTHORIZED,
                Response::HTTP_FORBIDDEN,
                Response::HTTP_NOT_FOUND,
                419,
                Response::HTTP_TOO_MANY_REQUESTS,
                Response::HTTP_INTERNAL_SERVER_ERROR,
                Response::HTTP_SERVICE_UNAVAILABLE,
            ], true)) {
                return null;
            }

            // Custom error page only when APP_DEBUG=false; debug mode keeps Laravel's
            // default error screen so the real message/trace stays visible.
            if (config('app.debug')) {
                return null;
            }

            return Inertia::render('Error', [
                'status' => $status,
                'homeUrl' => $request->user() ? route('dashboard') : url('/'),
                'homeLabel' => $request->user() ? 'Volver al panel' : 'Volver al inicio',
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();
