<?php

namespace App\Services\Diagnostics;

use App\Logging\RedactSensitiveData;
use BackedEnum;
use DateTimeInterface;

class AuditValues
{
    public function clean(mixed $value, ?string $key = null, int $depth = 0): mixed
    {
        $redactor = app(RedactSensitiveData::class);
        if ($key !== null && $this->isSensitiveKey($key)) {
            return $value === null ? null : '[ukryto]';
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }
        if (is_array($value)) {
            if ($depth >= max(1, (int) config('diagnostics.audit_max_depth'))) {
                return '[pominięto: limit zagnieżdżenia]';
            }
            $limit = max(1, (int) config('diagnostics.audit_max_items'));
            $result = [];
            foreach (array_slice($value, 0, $limit, true) as $itemKey => $item) {
                $result[$itemKey] = $this->clean($item, (string) $itemKey, $depth + 1);
            }
            if (count($value) > $limit) {
                $result['_omitted_items'] = count($value) - $limit;
            }
            return $result;
        }
        if (is_string($value)) {
            $text = $redactor->text($value, redactPersonalData: false);
            $limit = max(1, (int) config('diagnostics.audit_max_value_length'));
            return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit).'… [skrócono]' : $text;
        }

        return is_object($value) ? ['type' => $value::class] : $value;
    }

    public function isSensitiveKey(string $key): bool
    {
        $field = str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key;
        return ! in_array($field, ['tokenable_id', 'tokenable_type'], true)
            && app(RedactSensitiveData::class)->isSensitiveKey($key);
    }
}
