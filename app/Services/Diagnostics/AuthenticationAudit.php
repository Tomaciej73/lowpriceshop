<?php

namespace App\Services\Diagnostics;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Log;

class AuthenticationAudit
{
    public function login(Login $event): void
    {
        $this->authenticated('auth.login', $event->user, $event->guard, 'zalogował się do aplikacji');
    }

    public function logout(Logout $event): void
    {
        $this->authenticated('auth.logout', $event->user, $event->guard, 'wylogował się z aplikacji');
    }

    private function authenticated(string $event, $user, string $guard, string $description): void
    {
        $identity = app(AuditIdentity::class);
        $actor = $identity->snapshot($user);
        $message = $identity->label($actor).($actor['id'] !== null ? ' (#'.$actor['id'].')' : '').' '.$description.'.';
        $context = ['event' => $event, 'actor_id' => $actor['id'], 'guard' => $guard];
        $context['audit'] = app(AuditEvent::class)->details($event, $message, $context, ['actor' => $actor]);
        request()->attributes->set('audit.auth_result_logged', true);
        Log::info($message, $context);
    }

    public function failed(Failed $event): void
    {
        $pending = request()->attributes->get('audit.auth_pending_verification', false);
        $denied = request()->attributes->get('audit.auth_access_denied', false);
        $reason = $pending ? 'email_verification_required' : ($denied ? 'panel_access_denied' : 'invalid_credentials');
        $message = $pending ? 'Hasło jest poprawne. Logowanie wymaga potwierdzenia adresu e-mail.'
            : ($denied ? 'Odrzucono logowanie: konto nie ma dostępu do panelu.' : 'Odrzucono logowanie: nieprawidłowe dane uwierzytelniające.');
        $identity = app(AuditIdentity::class);
        // A claimed email is not proof that its owner made this attempt.
        $actor = $identity->snapshot(null, false);
        $actor['type'] = 'guest';
        $subject = $event->user ? $identity->snapshot($event->user, false) : null;
        $context = ['event' => 'auth.failed', 'actor_id' => null, 'guard' => $event->guard, 'reason' => $reason];
        $context['audit'] = app(AuditEvent::class)->details('auth.failed', $message, $context, [
            'actor' => $actor, 'subject' => $subject,
            'intent' => ['action' => 'sign_in', 'description' => 'Logowanie do aplikacji',
                'claimed_email' => $event->credentials['email'] ?? null, 'requested_calls' => app(AuditEvent::class)->requestedAction()],
            'result' => ['status' => $pending ? 'pending_verification' : 'rejected', 'description' => $message,
                'reason' => $reason, 'primary_factor_verified' => $pending || $denied],
        ]);
        request()->attributes->set('audit.auth_result_logged', true);
        Log::log($pending ? 'info' : 'warning', $message, $context);
    }
}
