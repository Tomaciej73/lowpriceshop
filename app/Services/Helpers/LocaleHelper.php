<?php

namespace App\Services\Helpers;

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Locales;

class LocaleHelper
{
    /**
     * This is only used to populate settings to the database, after
     * that it should be retrieved from the settings table.
     */
    public static function getAppLocaleSettings(): array
    {
        return [
            'locale' => config('app.locale', 'en'),
            'currency' => CurrencyHelper::getCurrencyFromLocale(
                config('app.currency_locale', 'en_US')
            )['iso'] ?? 'USD',
        ];
    }

    /**
     * Convert an ICU locale ID (`en_AU`, as stored in settings) to a BCP-47 language
     * tag (`en-AU`). API clients feed this straight into `Intl.NumberFormat`, which
     * rejects the underscore form.
     */
    public static function toBcp47(?string $locale): string
    {
        return str_replace('_', '-', (string) $locale);
    }

    public static function getAllLocalesAsOptions(): array
    {
        return collect(Locales::getNames(app()->getLocale()))
            ->mapWithKeys(fn ($name, $locale) => [
                $locale => $locale.' ('.$name.')',
            ])
            ->toArray();
    }

    /** Existing settings can still display a retired currency until it is changed. */
    public static function getAllCurrencyLocalesAsOptions(array $saved = []): array
    {
        $active = new ISOCurrencies;

        return collect(Currencies::getNames(app()->getLocale()))
            ->mapWithKeys(function (string $name, string $iso) use ($active, $saved): array {
                $isActive = $active->contains(new Currency($iso));
                if (! $isActive && ! in_array($iso, $saved, true)) {
                    return [];
                }

                return [$iso => $iso.' ('.$name.')'.($isActive ? '' : ' · '.__('Historical currency'))];
            })
            ->sort()
            ->toArray();
    }
}
