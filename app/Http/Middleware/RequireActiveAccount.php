<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user() ?? ($request->bearerToken() ? $request->user('sanctum') : null);
        if ($user === null) {
            return $next($request);
        }
        if (! $user->hasVerifiedEmail()) {
            \Illuminate\Support\Facades\Log::warning('Odrzucono dostęp konta bez potwierdzonego adresu e-mail.', ['event' => 'auth.email_verification_required', 'actor_id' => $user->id]);
            if ($request->expectsJson() || $request->is('api/*')) {
                abort(403, __('Confirm your email address to access your account.'));
            }

            return redirect()->route('filament.admin.auth.verify-email');
        }
        if ($request->hasSession() && ! ($user->currentAccessToken() instanceof PersonalAccessToken)
            && (int) $request->session()->get('account.auth_version', -1) !== (int) $user->auth_version) {
            \Illuminate\Support\Facades\Log::warning('Odrzucono unieważnioną sesję użytkownika.', ['event' => 'auth.session_revoked', 'actor_id' => $user->id]);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() ? response()->json(['message' => __('Your session has expired. Please sign in again.')], 401)
                : redirect()->route('filament.admin.auth.login');
        }

        return $next($request);
    }
}
