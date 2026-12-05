<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Locales;

/** Personal search choices. Server environment variables are not user preferences. */
class SearchPreferences
{
    private array $values;

    public function __construct(array $values = [])
    {
        $defaults = self::defaults();
        $this->values = array_replace($defaults, array_intersect_key($values, $defaults));
        $this->values['countries'] = array_values(array_unique(array_map(fn ($code) => strtoupper(trim($code)), $this->values['countries'])));
    }

    public static function defaults(): array
    {
        return json_decode(file_get_contents(resource_path('data/search-defaults.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function forUser(?int $userId): self
    {
        if ($userId === null) {
            return new self;
        }
        $user = User::find($userId);

        return new self($user ? ($user->search_preferences ?? []) : ['providers' => []]);
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function toArray(): array
    {
        return $this->values;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->values, JSON_THROW_ON_ERROR));
    }

    public function uses(string $provider): bool
    {
        return in_array($provider, $this->values['providers'], true);
    }

    /** @return list<string> */
    public function fallbackCountries(): array
    {
        $countries = $this->values['countries'];
        $primary = strtoupper(trim((string) $this->values['primary_country']));
        $supported = array_keys(self::countryMetadata());

        if (array_intersect($countries, ['ALL', '*']) !== []) {
            return in_array($primary, $supported, true) ? [$primary, 'ALL'] : ['ALL'];
        }

        $countries = array_values(array_intersect($countries, $supported));

        return in_array($primary, $countries, true)
            ? array_merge([$primary], array_values(array_diff($countries, [$primary])))
            : $countries;
    }

    public function fallbackLanguage(): ?string
    {
        $language = strtolower(str_replace('_', '-', trim((string) $this->values['language'])));

        return in_array($language, ['', 'all'], true) ? null : $language;
    }

    public function allowsResult(string $title, string $url): bool
    {
        $title = Str::lower(Str::ascii($title));
        foreach ($this->values['excluded_terms'] as $term) {
            $term = Str::lower(Str::ascii(trim($term)));
            if ($term !== '' && str_contains($title, $term)) {
                return false;
            }
        }
        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
        foreach ($this->values['excluded_domains'] as $domain) {
            $domain = strtolower(trim($domain, '. '));
            if ($domain !== '' && ($host === $domain || str_ends_with($host, '.'.$domain))) {
                return false;
            }
        }

        return true;
    }

    public static function countryMetadata(): array
    {
        return json_decode(file_get_contents(base_path('services/discovery/countries.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public static function countryOptions(): array
    {
        $options = [];
        foreach (array_keys(self::countryMetadata()) as $code) {
            $options[$code] = Countries::getName($code, app()->getLocale()).' ('.$code.')';
        }
        asort($options, SORT_LOCALE_STRING);

        return $options;
    }

    public static function languageOptions(): array
    {
        $options = ['all' => __('All languages')];
        foreach (self::countryMetadata() as $code => $country) {
            $locale = str_replace('_', '-', $country['hl']);
            if (! str_contains($locale, '-')) { $locale .= '-'.$code; }
            $options[$locale] = Locales::getName(str_replace('-', '_', $locale), app()->getLocale());
        }

        return $options;
    }

    public static function providerOptions(): array
    {
        return ['discovery' => __('Shopping search'), 'searxng' => __('Web search'), 'product_sources' => __('My product sources')];
    }
}
