<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuditRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid();
        $request->attributes->set('diagnostic_request_id', $id);
        Context::add('request_id', $id);
        $started = microtime(true);
        $status = 500;
        try {
            $response = $next($request);
            $status = $response->getStatusCode();
            $response->headers->set('X-Request-ID', $id);
            return $response;
        } catch (Throwable $error) {
            $status = match (true) {
                $error instanceof \Illuminate\Auth\AuthenticationException => 401,
                $error instanceof \Illuminate\Auth\Access\AuthorizationException => 403,
                $error instanceof \Illuminate\Validation\ValidationException => 422,
                method_exists($error, 'getStatusCode') => $error->getStatusCode(),
                default => 500,
            };
            if ($request->route() && ($status >= 500 || in_array($status, [401, 403], true))
                && ! $request->attributes->get('audit.failure_logged')) {
                $message = $status >= 500 ? 'Operacja aplikacji zakończyła się błędem.' : 'Odrzucono operację: wymagane logowanie lub uprawnienia.';
                $context = ['event' => 'operation.failed', 'actor_id' => $request->user()?->getAuthIdentifier(),
                    'status' => $status, 'error_type' => $error::class];
                $context['audit'] = app(\App\Services\Diagnostics\AuditEvent::class)->details('operation.failed', $message, $context, [
                    'result' => ['status' => $status >= 500 ? 'failed' : 'rejected', 'description' => $message,
                        'reason' => $status === 401 ? 'authentication_required' : ($status === 403 ? 'access_denied' : 'execution_failed')],
                ]);
                Log::log($status >= 500 ? 'error' : 'warning', $message, $context);
            }
            throw $error;
        } finally {
            if (config('diagnostics.audit_requests') && $request->path() !== 'up') {
                $actions = $this->actions($request);
                if ($actions !== ['account-mail-status.refreshStatus']) {
                    Log::log($status >= 500 ? 'error' : ($status >= 400 ? 'warning' : 'info'), 'Obsłużono żądanie aplikacji.', [
                        'event' => 'http.request', 'request_id' => $id,
                        'actor_id' => $request->user()?->getAuthIdentifier(),
                        'method' => $request->method(), 'route' => $request->route()?->getName(),
                        'actions' => $actions, 'status' => $status, 'duration_ms' => round((microtime(true) - $started) * 1000),
                    ]);
                }
            }
            Context::forget('request_id');
        }
    }

    private function actions(Request $request): array
    {
        if (! $request->routeIs('livewire.update')) {
            return [];
        }
        $actions = [];
        foreach (array_slice((array) $request->input('components', []), 0, 20) as $component) {
            if (! is_array($component) || ! is_string($component['snapshot'] ?? null)) {
                continue;
            }
            $snapshot = json_decode($component['snapshot'], true);
            $name = data_get($snapshot, 'memo.name', 'unknown');
            foreach (array_slice((array) ($component['calls'] ?? []), 0, 20) as $call) {
                if (! is_array($call)) {
                    continue;
                }
                $method = $call['method'] ?? '';
                if (is_string($name) && is_string($method) && preg_match('/^[a-zA-Z0-9_.-]{1,160}$/D', $name) && preg_match('/^\$?[a-zA-Z0-9_]{1,64}$/D', $method)) {
                    $actions[] = $name.'.'.$method;
                }
            }
        }
        return $actions;
    }
}
