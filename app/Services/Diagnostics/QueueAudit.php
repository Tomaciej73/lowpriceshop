<?php

namespace App\Services\Diagnostics;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

class QueueAudit
{
    private array $parents = [];

    public function capture(): array
    {
        return ['cenowiec_audit' => app(AuditValues::class)->clean([
            'initiator' => app(AuditIdentity::class)->current(),
            'requested_calls' => Context::getHidden('audit.queue')['requested_calls'] ?? app(AuditEvent::class)->requestedAction(),
            'request_id' => Context::get('request_id'),
        ])];
    }

    public function started($event): void
    {
        $this->enter($event);
        Log::info('Rozpoczęto zadanie kolejki.', ['event' => 'queue.started', ...$this->job($event)]);
    }

    private function enter($event): void
    {
        // Only a job active in this process is a runtime parent. Context hydrated
        // from an asynchronous dispatch must not survive after the job finishes.
        $nested = $this->parents !== [];
        $this->parents[spl_object_id($event->job)] = [
            'queue' => $nested ? Context::getHidden('audit.queue') : null,
            'execution' => $nested ? Context::getHidden('audit.execution') : null,
        ];
        Context::forgetHidden(['audit.queue', 'audit.execution']);
        $metadata = $event->job->payload()['cenowiec_audit'] ?? [];
        Context::addHidden('audit.queue', $metadata);
        Context::addHidden('audit.execution', ['type' => 'queue', 'instance' => spl_object_id($event->job), ...$this->job($event)]);
    }

    public function finished($event): void
    {
        try {
            // A handler may call fail() and return normally. JobProcessed is
            // emitted in that case too, but it does not mean success.
            if ($event->job->hasFailed()) {
                return;
            }
            $released = $event->job->isReleased();
            Log::info($released ? 'Zadanie zwrócono do kolejki.' : 'Zakończono obsługę zadania kolejki.',
                ['event' => $released ? 'queue.released' : 'queue.finished', ...$this->job($event)]);
        } finally {
            $this->clear($event);
        }
    }

    public function failed($event): void
    {
        // JobFailed can also be emitted while retrying an older job outside a worker.
        if ((Context::getHidden('audit.execution')['instance'] ?? null) !== spl_object_id($event->job)) {
            $this->enter($event);
        }
        try {
            Log::error('Zadanie kolejki zakończyło się błędem.', ['event' => 'queue.failed', ...$this->job($event),
                'error_type' => $event->exception::class,
                'reason' => app(\App\Logging\RedactSensitiveData::class)->text($event->exception->getMessage())]);
        } finally {
            $this->clear($event);
        }
    }

    public function exception($event): void
    {
        try {
            if (! $event->job->hasFailed()) {
                Log::warning('Próba wykonania zadania nie powiodła się. Sprawdź kolejne próby lub stan zadania.', [
                    'event' => 'queue.attempt_failed', ...$this->job($event), 'error_type' => $event->exception::class,
                    'reason' => app(\App\Logging\RedactSensitiveData::class)->text($event->exception->getMessage()),
                ]);
            }
        } finally {
            $this->clear($event);
        }
    }

    private function job($event): array
    {
        return ['job_type' => $event->job->resolveName(), 'job_id' => $event->job->getJobId(), 'attempt' => $event->job->attempts()];
    }

    private function clear($event): void
    {
        if (($instance = Context::getHidden('audit.execution')['instance'] ?? null) !== null && $instance !== spl_object_id($event->job)) {
            return;
        }
        Context::forgetHidden(['audit.queue', 'audit.execution']);
        $parent = $this->parents[spl_object_id($event->job)] ?? [];
        unset($this->parents[spl_object_id($event->job)]);
        foreach (['queue', 'execution'] as $name) {
            if (($parent[$name] ?? null) !== null) {
                Context::addHidden('audit.'.$name, $parent[$name]);
            }
        }
    }
}
