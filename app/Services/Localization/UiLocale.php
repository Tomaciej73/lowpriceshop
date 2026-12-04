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
        $locale = self::preference();
        if (self::valid($locale) && app()->getLocale() !== $locale) {
            app()->setLocale($locale);
            // Navigation items contain rendered labels and must be rebuilt too.
            app()->forgetInstance(\Filament\Navigation\NavigationManager::class);
        }
    }

    public static function preference(): string
    {
        // A concurrent polling response can save an older copy of the session.
        // Once the account has an explicit preference, that persisted choice wins.
        $accountLocale = auth()->user()?->ui_locale;
        $locale = self::valid($accountLocale) ? $accountLocale : session('ui_locale', config('app.locale'));
        return self::valid($locale) ? $locale : config('app.locale');
    }
}
