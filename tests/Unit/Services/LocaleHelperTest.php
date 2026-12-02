<?php

namespace Tests\Unit\Services;

use App\Services\Helpers\LocaleHelper;
use Tests\TestCase;

class LocaleHelperTest extends TestCase
{
    public function test_get_all_locales_grouped_as_options()
    {
        app()->setLocale('en');
        $locales = LocaleHelper::getAllLocalesAsOptions();

        $expected = [
            'en' => 'en (English)',
            'en_US' => 'en_US (English (United States))',
            'es' => 'es (Spanish)',
            'fr' => 'fr (French)',
        ];

        foreach ($expected as $locale => $label) {
            $this->assertSame($label, $locales[$locale]);
        }
    }

    public function test_get_all_locale_currencies_grouped_as_options()
    {
        app()->setLocale('en');
        $locales = LocaleHelper::getAllCurrencyLocalesAsOptions();

        $expected = [
            'USD' => 'USD (US Dollar)',
            'AUD' => 'AUD (Australian Dollar)',
            'BRL' => 'BRL (Brazilian Real)',
            'CAD' => 'CAD (Canadian Dollar)',
            'CHF' => 'CHF (Swiss Franc)',
        ];

        foreach ($expected as $iso => $label) {
            $this->assertSame($label, $locales[$iso]);
        }
    }

    public function test_option_names_follow_the_interface_language(): void
    {
        app()->setLocale('pl');

        $this->assertSame('pl (polski)', LocaleHelper::getAllLocalesAsOptions()['pl']);
        $this->assertStringContainsString('Stany Zjednoczone', LocaleHelper::getAllLocalesAsOptions()['en_US']);
        $this->assertStringContainsString('złoty', LocaleHelper::getAllCurrencyLocalesAsOptions()['PLN']);

        app()->setLocale('en');

        $this->assertSame('pl (Polish)', LocaleHelper::getAllLocalesAsOptions()['pl']);
        $this->assertStringContainsString('Polish Zloty', LocaleHelper::getAllCurrencyLocalesAsOptions()['PLN']);
    }
}
