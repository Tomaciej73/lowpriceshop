<?php

namespace App\Services\Localization;

use Throwable;

class UiMessage
{
    private static ?array $legacyPatterns = null;

    public static function token(string $key, array $parameters = []): array
    {
        return ['key' => $key, 'parameters' => $parameters];
    }

    public static function entry(string $key, array $parameters = [], array $data = []): array
    {
        return ['message_key' => $key, 'parameters' => $parameters, 'message' => self::render(self::token($key, $parameters)),
            'data' => $data, 'timestamp' => now()->toDateTimeString()];
    }

    public static function render(array|string|null $message, ?string $locale = null): string
    {
        if ($message === null) {
            return '';
        }
        if (is_string($message)) {
            $message = self::fromLegacy($message);
        }
        $key = $message['message_key'] ?? $message['key'] ?? null;
        if ($key === null) {
            return self::render($message['message'] ?? '', $locale);
        }
        $parameters = array_map(fn ($value) => is_array($value) && isset($value['key']) ? self::render($value, $locale) : $value, $message['parameters'] ?? []);

        return isset($parameters['count']) && is_numeric($parameters['count'])
            ? trans_choice($key, (int) $parameters['count'], $parameters, $locale)
            : __($key, $parameters, $locale);
    }

    /** Compatibility for historical messages saved before translation keys were stored. */
    public static function fromLegacy(string $message): array
    {
        if (self::$legacyPatterns === null) {
            $catalog = json_decode(file_get_contents(lang_path('pl.json')), true, flags: JSON_THROW_ON_ERROR);
            $exact = [];
            $templates = [];
            foreach ($catalog as $key => $polish) {
                foreach (array_unique([$key, $polish]) as $text) {
                    if (! preg_match('/(?<![\w:]):([A-Za-z_][A-Za-z_0-9]*)/', $text)) {
                        $exact[$text] ??= $key;
                        continue;
                    }
                    preg_match_all('/(?<![\w:]):([A-Za-z_][A-Za-z_0-9]*)/', $text, $slots, PREG_OFFSET_CAPTURE);
                    $names = [];
                    $pattern = '';
                    $offset = 0;
                    $literalLength = 0;
                    foreach ($slots[0] as $index => [$slot, $position]) {
                        $literal = substr($text, $offset, $position - $offset);
                        $literalLength += strlen($literal);
                        $pattern .= preg_quote($literal, '~').'(.*?)';
                        $names[] = $slots[1][$index][0];
                        $offset = $position + strlen($slot);
                    }
                    $literalLength += strlen(substr($text, $offset));
                    $pattern .= preg_quote(substr($text, $offset), '~');
                    if ($literalLength < 4) continue;
                    $templates[] = ['pattern' => '~\A'.$pattern.'\z~su', 'key' => $key, 'names' => $names, 'length' => strlen($text)];
                }
            }
            usort($templates, fn ($a, $b) => $b['length'] <=> $a['length']);
            self::$legacyPatterns = compact('exact', 'templates');
        }
        if (isset(self::$legacyPatterns['exact'][$message])) {
            return self::token(self::$legacyPatterns['exact'][$message]);
        }
        foreach (self::$legacyPatterns['templates'] as $template) {
            if (preg_match($template['pattern'], $message, $matches)) {
                $parameters = [];
                foreach ($template['names'] as $index => $name) {
                    $value = $matches[$index + 1];
                    $parameters[$name] = $name === 'reason' ? self::fromLegacy($value) : ($name === 'error' ? self::failure($value) : $value);
                }
                return self::token($template['key'], $parameters);
            }
        }

        return self::token($message);
    }

    public static function failure(Throwable|string $error): array
    {
        $details = $error instanceof Throwable ? $error->getMessage() : $error;

        return self::token(match (true) {
            str_contains($details, 'cURL error 28'), str_contains(strtolower($details), 'timed out') => 'The service did not respond in time.',
            str_contains($details, 'cURL error 6') => 'The service address could not be resolved.',
            str_contains($details, 'cURL error 7') => 'The service could not be reached.',
            default => 'The service could not complete this operation.',
        });
    }
}
