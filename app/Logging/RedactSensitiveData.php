<?php

namespace App\Logging;

use App\Services\Diagnostics\AuditDetails;
use Monolog\LogRecord;
use Throwable;

class RedactSensitiveData
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(message: $this->text($record->message), context: $this->clean($record->context), extra: $this->clean($record->extra));
    }

    public function clean(mixed $value, ?string $key = null): mixed
    {
        if ($key === 'request_id' && is_string($value) && \Illuminate\Support\Str::isUuid($value)) {
            return $value;
        }
        if ($key !== null && $this->isSensitiveKey($key)) {
            return '[ukryto]';
        }
        if ($key !== null && preg_match('/(?:^|[_.-])(?:phone|telephone|mobile)(?:$|[_.-])/i', $key)) {
            return $value === null ? null : '[telefon ukryty]';
        }
        if ($value instanceof AuditDetails) {
            return $value;
        }
        if ($value instanceof Throwable) {
            return ['type' => $value::class, 'message' => $this->text($value->getMessage()), 'file' => basename($value->getFile()), 'line' => $value->getLine()];
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $itemKey => $item) {
                $result[$itemKey] = $this->clean($item, (string) $itemKey);
            }
            return $result;
        }
        if (is_string($value)) {
            return $this->text($value);
        }
        // Avoid serializing arbitrary models, requests or mail messages into logs.
        return is_object($value) ? ['type' => $value::class] : $value;
    }

    public function isSensitiveKey(string $key): bool
    {
        $key = strtolower(preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $key));
        return (bool) preg_match('/password|passwd|secret|token|api[_-]?key|authorization|cookie|payload|body|credentials|snapshot|private[_-]?key|webhook|(?:^|[_.-])(?:code|pin|key|headers?)(?:$|[_.-])/', $key);
    }

    public function text(string $text, bool $redactPersonalData = true): string
    {
        foreach (['app.key', 'database.connections.mysql.password', 'database.connections.mariadb.password', 'mail.mailers.smtp.password', 'mail.mailers.smtp.username', 'services.discovery.api_key', 'discovery.api_key'] as $name) {
            if (! $redactPersonalData && $name === 'mail.mailers.smtp.username') {
                continue;
            }
            $secret = config($name);
            if (is_string($secret) && $secret !== '') {
                $text = str_replace($secret, '[ukryto]', $text);
            }
        }
        $text = preg_replace('~(https?://)[^\s/@:]+:[^\s/@]+@~i', '$1[ukryto]@', $text);
        $text = preg_replace('/\b(?:Bearer|Basic)\s+[^\s"<>]+/i', '[ukryto]', $text);
        $text = preg_replace('/\bAUTH\s+(?:PLAIN|LOGIN)\s+[^\s"<>]+/i', 'AUTH [ukryto]', $text);
        $text = preg_replace('/((?:password|passwd|secret|token|api_key|authorization|cookie)["\x27]?\s*[:=]\s*)(?:"[^"]*"|\x27[^\x27]*\x27|[^\s,;}]+)/i', '$1[ukryto]', $text);
        $text = preg_replace('/([?&#](?:token|code|email|password|key|api_key)=)[^\s&#"<>]+/i', '$1[ukryto]', $text);
        if ($redactPersonalData) {
            $text = preg_replace('/((?:phone|telephone|mobile)["\x27]?\s*[:=]\s*)(?:"[^"]*"|\x27[^\x27]*\x27|[+0-9 ()-]+)/i', '$1"[telefon ukryty]"', $text);
            $text = preg_replace('/[A-Z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[e-mail ukryty]', $text);
            $text = preg_replace('/\b[0-9]{6,8}\b/', '[ukryto]', $text);
        }
        $text = preg_replace('/\b[a-f0-9]{64}\b/i', '[ukryto]', $text);

        return $text;
    }
}
