<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Módulos activables por flag (config/features.php): apagado = 404,
 * como si no existiera. Los datos quedan dormidos, nada se borra;
 * encender el flag revive rutas, menú y permisos tal cual.
 */
class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless((bool) config("features.{$feature}", false), 404);

        return $next($request);
    }
}
