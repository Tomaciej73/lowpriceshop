<?php

namespace App\Logging;

use App\Services\Diagnostics\AuditEvent;
use Monolog\LogRecord;

class EnrichAuditContext
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $event = $record->context['event'] ?? null;
        if (! is_string($event) || isset($record->context['audit']) || in_array($event, ['http.request', 'queue.heartbeat'], true)) {
            return $record;
        }
        try {
            return $record->with(context: [...$record->context,
                'audit' => app(AuditEvent::class)->details($event, $record->message, $record->context)]);
        } catch (\Throwable $error) {
            // Diagnostics must remain usable when the database or auth provider is unavailable.
            return $record->with(context: [...$record->context, 'audit_enrichment_error' => $error::class]);
        }
    }
}
