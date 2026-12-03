<?php

namespace App\Livewire\Hooks;

use App\Services\Diagnostics\AuditEvent;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\ComponentHook;
use Throwable;

class AuditComponentFailure extends ComponentHook
{
    private ?string $method = null;

    public function call(string $method): void
    {
        $this->method = $method;
    }

    public function exception(Throwable $error, $stopPropagation): void
    {
        if (request()->attributes->get('audit.auth_result_logged') && $this->component instanceof \App\Filament\Pages\Login) {
            return;
        }
        // Inline validation and refreshes are not submitted business operations.
        if ($this->method === null || str_starts_with($this->method, '$') || in_array($this->method, ['validateOnly', 'refreshStatus'], true)) {
            return;
        }
        $validation = $error instanceof ValidationException;
        $denied = $error instanceof AuthorizationException
            || ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $error->getStatusCode() === 403);
        $failure = request()->attributes->get('audit.operation_failure.'.$this->component->getId());
        $failed = is_array($failure) || (! $validation && ! $denied);
        $message = is_array($failure) ? $failure['reason'] : ($validation ? 'Odrzucono operację: dane formularza nie przeszły walidacji.'
            : ($denied ? 'Odrzucono operację: brak wymaganych uprawnień.' : 'Operacja zakończyła się błędem.'));
        $event = $failed ? 'operation.failed' : ($validation ? 'account.validation_failed' : 'operation.failed');
        $record = $this->component instanceof EditRecord ? $this->component->getRecord() : null;
        $context = ['event' => $event, 'actor_id' => auth()->id(), 'component' => $this->component::class,
            'method' => $this->method, 'error_type' => $failure['error_type'] ?? $error::class];
        $context['audit'] = app(AuditEvent::class)->details($event, $message, $context, [
            'entity' => $record ? ['type' => class_basename($record), 'id' => $record->getKey(), 'name' => $record->name ?? $record->title] : null,
            'intent' => ['action' => $this->method, 'description' => 'Wykonanie operacji formularza',
                'component' => $this->component::class, 'requested_calls' => [$this->component->getName().'.'.$this->method],
                'attempted_values' => get_object_vars($this->component)['data'] ?? [],
                'validation_errors' => $validation ? $error->errors() : null],
            'result' => ['status' => $failed ? 'failed' : 'rejected', 'description' => $message,
                'reason' => $failure['error_code'] ?? ($validation ? 'validation_failed' : ($denied ? 'access_denied' : 'execution_failed')),
                'failure_details' => $failure['details'] ?? null],
        ]);
        request()->attributes->set('audit.failure_logged', true);
        Log::log($failed ? 'error' : 'warning', $message, $context);
    }
}
