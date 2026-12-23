<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MagicLoginController extends Controller
{
    private const CACHE_PREFIX = 'magic-login:';

    private const TTL_MINUTES = 15;

    public function __construct(
        protected readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Genera un enlace de acceso temporal de un solo uso para un usuario.
     * Solo super-admin y solo con FEATURE_MAGIC_LOGIN encendido (dev).
     * La URL se muestra una vez vía flash; en Cache solo vive el hash.
     */
    public function store(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $token = Str::random(64);

        Cache::put(
            self::CACHE_PREFIX.hash('sha256', $token),
            ['user_id' => $user->id, 'generated_by' => $request->user()->id],
            now()->addMinutes(self::TTL_MINUTES),
        );

        $this->auditLogService->log(
            event: 'magic_login.generated',
            module: 'users',
            auditable: $user,
            description: 'Enlace mágico de acceso temporal generado.',
            meta: ['expires_in_minutes' => self::TTL_MINUTES],
        );

        return back()
            ->with('success', 'Enlace mágico generado. Caduca en '.self::TTL_MINUTES.' minutos y sirve una sola vez.')
            ->with('magicLoginUrl', route('magic-login.consume', ['token' => $token]));
    }

    /**
     * Consume el enlace: un solo uso, caduca a los 15 minutos.
     */
    public function consume(Request $request, string $token): RedirectResponse
    {
        $payload = Cache::pull(self::CACHE_PREFIX.hash('sha256', $token));

        abort_unless(is_array($payload) && isset($payload['user_id']), 404);

        $user = User::find($payload['user_id']);

        abort_unless($user, 404);

        Auth::login($user);
        $request->session()->regenerate();

        $this->auditLogService->log(
            event: 'magic_login.consumed',
            module: 'users',
            auditable: $user,
            description: 'Acceso con enlace mágico temporal.',
            meta: ['generated_by' => $payload['generated_by'] ?? null],
            actor: $user,
        );

        return redirect()->route('dashboard.access');
    }
}
