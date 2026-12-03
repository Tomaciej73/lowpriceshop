<?php

namespace App\Services\Diagnostics;

use JsonSerializable;

/** Immutable, sanitized audit data. Ordinary log context keeps its stricter redaction. */
final readonly class AuditDetails implements JsonSerializable
{
    private array $values;

    public function __construct(array $values)
    {
        $cleaner = app(AuditValues::class);
        $safe = $cleaner->clean($values);
        if (! array_key_exists('changes', $values)) {
            $this->values = $safe;
            return;
        }
        $changes = [];
        $limit = max(1, (int) config('diagnostics.audit_max_items'));
        foreach (array_slice($values['changes'] ?? [], 0, $limit, true) as $field => $change) {
            $changes[$field] = [
                'before' => $cleaner->clean($change['before'], $field),
                'after' => $cleaner->clean($change['after'], $field),
                'change' => $change['change'],
            ];
            if ($cleaner->isSensitiveKey($field)) {
                $changes[$field]['redacted'] = true;
            }
        }
        if (count($values['changes'] ?? []) > $limit) {
            $changes['_omitted_fields'] = count($values['changes']) - $limit;
        }
        $safe['changes'] = $changes;
        $this->values = $safe;
    }

    public function jsonSerialize(): array
    {
        return $this->values;
    }
}
