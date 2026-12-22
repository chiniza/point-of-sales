<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConfirmablePasswordController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLogService
    ) {}

    /**
     * Show the confirm password view.
     */
    public function show(): Response
    {
        return Inertia::render('Auth/ConfirmPassword', [
            'challenge' => session('security.step_up_context'),
        ]);
    }

    /**
     * Confirm the user's password.
     */
    public function store(Request $request): RedirectResponse
    {
        if (! Auth::guard('web')->validate([
            'email' => $request->user()->email,
            'password' => $request->password,
        ])) {
            $this->auditLogService->log(
                event: 'auth.password_confirmation_failed',
                module: 'auth',
                auditable: $request->user(),
                description: 'La confirmación de contraseña para la acción sensible falló.',
                meta: [
                    'severity' => 'warning',
                    'route' => $request->route()?->getName(),
                    'challenge' => session('security.step_up_context'),
                ],
            );

            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        $challenge = $request->session()->pull('security.step_up_context');

        $this->auditLogService->log(
            event: 'auth.password_confirmed',
            module: 'auth',
            auditable: $request->user(),
            description: 'La contraseña se volvió a confirmar correctamente.',
            meta: [
                'severity' => 'info',
                'route' => $request->route()?->getName(),
                'challenge' => $challenge,
            ],
        );
        $this->auditLogService->log(
            event: 'security.privileged_action_confirmed',
            module: 'security',
            auditable: $request->user(),
            description: 'Acción sensible autorizada tras confirmar la contraseña.',
            meta: [
                'severity' => 'high',
                'challenge' => $challenge,
            ],
        );

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
