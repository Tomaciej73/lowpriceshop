<?php

namespace App\Services\Localization;

class UiLocale
{
    public const SUPPORTED = ['pl', 'en'];

    public static function valid(mixed $locale): bool
    {
        return in_array($locale, self::SUPPORTED, true);
    }

    public static function applyPreference(): void
    {
        $locale = session('ui_locale', auth()->user()?->preferredLocale() ?? config('app.locale'));
        if (self::valid($locale) && app()->getLocale() !== $locale) {
            app()->setLocale($locale);
            // Navigation items contain rendered labels and must be rebuilt too.
            app()->forgetInstance(\Filament\Navigation\NavigationManager::class);
        }
    }
}
