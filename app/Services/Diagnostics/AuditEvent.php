<?php

namespace App\Services\Diagnostics;

use Illuminate\Support\Facades\Context;
use Laravel\Sanctum\PersonalAccessToken;

class AuditEvent
{
    public function definition(string $event): array
    {
        return match ($event) {
            'auth.login' => ['sign_in', 'Logowanie do aplikacji', 'succeeded'],
            'auth.failed' => ['sign_in', 'Logowanie do aplikacji', 'rejected'],
            'auth.logout' => ['sign_out', 'Wylogowanie z aplikacji', 'succeeded'],
            'account.validation_failed' => ['submit_form', 'Zapis lub potwierdzenie danych formularza', 'rejected'],
            'account.rate_limited' => ['submit_request', 'Wykonanie operacji konta', 'blocked'],
            'account.reset_lookup', 'account.reset_account_found' => ['reset_password', 'Sprawdzenie konta przed resetem hasła', 'running'],
            'account.reset_queued' => ['reset_password', 'Zlecenie wiadomości resetującej hasło', 'queued'],
            'account.reset_skipped' => ['reset_password', 'Przygotowanie resetu hasła', 'skipped'],
            'account.code_prepared' => ['prepare_confirmation', 'Przygotowanie potwierdzenia operacji konta', 'succeeded'],
            'account.email_change_requested' => ['change_email', 'Zmiana adresu e-mail', 'pending_verification'],
            'account.email_change_failed' => ['change_email', 'Zmiana adresu e-mail', 'failed'],
            'account.email_change_password_rejected' => ['confirm_email', 'Potwierdzenie zmiany adresu e-mail', 'rejected'],
            'account.verification_rejected' => ['confirm_email', 'Potwierdzenie adresu e-mail', 'rejected'],
            'account.email_verified' => ['confirm_email', 'Potwierdzenie adresu e-mail', 'succeeded'],
            'account.password_reset' => ['reset_password', 'Reset hasła i unieważnienie sesji', 'succeeded'],
            'account.reset_requested' => ['reset_password', 'Zgłoszenie resetu hasła', 'received'],
            'account.reset_mail_failed' => ['reset_password', 'Przygotowanie wiadomości resetującej hasło', 'failed'],
            'account.mail_unavailable', 'account.resend_failed', 'account.notice_failed' => ['send_email', 'Przygotowanie wiadomości konta', 'failed'],
            'account.registration_mail_failed' => ['register', 'Utworzenie i aktywacja konta', 'failed'],
            'account.mail_cooldown' => ['send_email', 'Ponowna wysyłka wiadomości', 'blocked'],
            'queue.started' => ['execute_job', 'Wykonanie zadania kolejki', 'running'],
            'queue.finished' => ['execute_job', 'Wykonanie zadania kolejki', 'succeeded'],
            'queue.failed' => ['execute_job', 'Wykonanie zadania kolejki', 'failed'],
            'queue.attempt_failed' => ['execute_job', 'Próba wykonania zadania kolejki', 'failed'],
            'queue.released' => ['execute_job', 'Zwrócenie zadania do kolejki', 'queued'],
            'operation.failed' => ['execute_operation', 'Wykonanie operacji aplikacji', 'failed'],
            'queue.worker_started' => ['start_worker', 'Uruchomienie procesu kolejki', 'succeeded'],
            'mail.queued', 'mail.dispatched' => ['send_email', 'Zlecenie wysyłki wiadomości', 'queued'],
            'mail.sending' => ['send_email', 'Wysłanie wiadomości do serwera pocztowego', 'running'],
            'mail.accepted' => ['submit_email', 'Przekazanie wiadomości serwerowi SMTP', 'succeeded'],
            'mail.retry' => ['send_email', 'Ponowienie wysyłki wiadomości', 'retrying'],
            'mail.failed' => ['send_email', 'Wysłanie wiadomości do serwera pocztowego', 'failed'],
            'mail.skipped' => ['send_email', 'Pominięcie zlecenia wysyłki', 'skipped'],
            'mail.cancelled' => ['send_email', 'Anulowanie nieaktualnej wiadomości', 'cancelled'],
            'mail.dispatch_failed' => ['dispatch_email', 'Przekazanie wiadomości do kolejki', 'failed'],
            'mail.transport' => ['send_email', 'Połączenie z serwerem pocztowym', 'running'],
            'mail.failure_details' => ['send_email', 'Wysłanie wiadomości do serwera pocztowego', 'failed'],
            'model.created' => ['create', 'Utworzenie rekordu', 'succeeded'],
            'model.updated', 'settings.updated' => ['update', 'Zmiana danych rekordu', 'succeeded'],
            'model.deleted' => ['delete', 'Usunięcie rekordu', 'succeeded'],
            default => [$event, 'Zdarzenie aplikacji', 'recorded'],
        };
    }

    public function source(): array
    {
        $user = auth()->user();
        $job = Context::getHidden('audit.execution');
        if (is_array($job)) {
            unset($job['instance']);
        }
        return ['route' => request()->route()?->getName(),
            'ip' => request()->route() ? request()->ip() : null,
            'user_agent' => request()->route() ? request()->userAgent() : null,
            'request_id' => Context::get('request_id'),
            'access_id' => $user?->currentAccessToken() instanceof PersonalAccessToken ? $user->currentAccessToken()->getKey() : null,
            'initiating_request_id' => Context::getHidden('audit.queue')['request_id'] ?? null,
            'execution' => $job ?? (request()->route() ? 'request' : 'console')];
    }

    public function requestedAction(): array
    {
        $actions = [];
        foreach (array_slice((array) request()->input('components', []), 0, (int) config('diagnostics.audit_max_items')) as $component) {
            if (! is_array($component) || ! is_string($component['snapshot'] ?? null)) {
                continue;
            }
            $name = data_get(json_decode($component['snapshot'], true), 'memo.name');
            foreach ((array) ($component['calls'] ?? []) as $call) {
                $method = is_array($call) ? ($call['method'] ?? null) : null;
                if (is_string($name) && is_string($method) && preg_match('/^[a-zA-Z0-9_.-]+$/D', $name)
                    && preg_match('/^\$?[a-zA-Z0-9_]+$/D', $method)) {
                    $actions[] = $name.'.'.$method;
                }
            }
        }
        return $actions;
    }

    public function details(string $event, string $message, array $context = [], array $overrides = []): AuditDetails
    {
        [$action, $description, $status] = $this->definition($event);
        $identity = app(AuditIdentity::class);
        $subject = array_key_exists('subject', $overrides) ? $overrides['subject']
            : (isset($context['user_id']) ? $identity->storedProfile($context['user_id']) : null);
        unset($context['audit']);
        return new AuditDetails(array_replace([
            'operation' => $action, 'occurred_at' => now()->toIso8601String(),
            'actor' => $overrides['actor'] ?? $identity->current(), 'subject' => $subject,
            'intent' => ['action' => $action, 'description' => $description,
                'requested_calls' => Context::getHidden('audit.queue')['requested_calls'] ?? $this->requestedAction()],
            'result' => ['status' => $status, 'description' => $message,
                'reason' => $context['reason'] ?? $context['error_code'] ?? null],
            'source' => $this->source(), 'details' => $context,
        ], $overrides));
    }
}
