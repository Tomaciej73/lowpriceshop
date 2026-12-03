<?php

namespace App\Services\Localization;

class UiNotification
{
    public static function localized(callable $build): array
    {
        $current = app()->getLocale();
        $versions = [];
        try {
            foreach (UiLocale::SUPPORTED as $locale) {
                app()->setLocale($locale);
                $versions[$locale] = $build();
            }
        } finally {
            app()->setLocale($current);
        }
        $data = $versions[$current] ?? $build();
        $data['_i18n'] = array_map(fn ($version) => \Illuminate\Support\Arr::only($version, ['title', 'body', 'actions']), $versions);

        return $data;
    }

    public static function present(array $data, ?string $type = null): array
    {
        $localized = $data['_i18n'][app()->getLocale()] ?? null;
        if (is_array($localized)) {
            return array_replace($data, $localized);
        }
        // Legacy records contain rendered text; keep user-provided product names intact.
        foreach (['title', 'body'] as $field) {
            if ($field === 'body' && $type === \App\Notifications\ScrapeFailNotification::class) continue;
            if (is_string($data[$field] ?? null)) {
                $data[$field] = UiMessage::render($data[$field]);
            }
        }
        foreach ($data['actions'] ?? [] as $index => $action) {
            if (is_string($action['label'] ?? null)) {
                $data['actions'][$index]['label'] = UiMessage::render($action['label']);
            }
        }

        return $data;
    }
}
