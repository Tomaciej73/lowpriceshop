<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class ProductDiscoveryService
{
    public array $diagnostics = [];

    public static function failureLabel(string $reason): string
    {
        return \App\Services\Localization\UiMessage::render(self::failureMessage($reason));
    }

    public static function failureMessage(string $reason): array
    {
        return \App\Services\Localization\UiMessage::token(match ($reason) {
            'captcha' => 'Google requires CAPTCHA verification',
            'captcha_paused' => 'Google Shopping is temporarily paused after a verification challenge',
            'verification_required' => 'Google requires confirmation in the operator browser',
            'timeout' => 'the search provider exceeded its time limit',
            'rate_limited' => 'the search provider is rate limiting requests',
            'provider_access_denied' => 'the search provider rejected its API key or permissions',
            default => 'the search provider is unavailable',
        });
    }
    public static function isEnabled(): bool
    {
        return (bool) config('services.discovery.enabled')
            && filled(config('services.discovery.base_url'))
            && filled(config('services.discovery.api_key'));
    }

    public function search(string $query, ?SearchPreferences $preferences = null): Collection
    {
        $this->diagnostics = [];
        if (! self::isEnabled()) {
            return collect();
        }

        $preferences ??= SearchPreferences::forUser(auth()->id());
        $countries = $preferences->get('countries');
        if ($countries === []) {
            return collect();
        }
        $countries = array_values(array_unique($countries));
        $primary = strtoupper(trim((string) $preferences->get('primary_country')));
        $scope = array_intersect(['ALL', '*'], $countries) ? 'wszystkie obsługiwane kraje' : implode(', ', $countries);
        logger()->info('Rozpoczęto wyszukiwanie ofert przez Discovery. Kraje: '.$scope.'.'.($primary !== '' ? ' Pierwszy kraj: '.$primary.'.' : ''), [
            'event' => 'search.provider_started', 'provider' => 'discovery', 'countries' => $countries, 'primary_country' => $primary,
        ]);

        $payload = [
            'countries' => $countries,
            'max_results' => max(1, min(100, (int) config('services.discovery.max_results', 30))),
        ];
        if ($primary !== '') {
            $payload['primary_country'] = $primary;
        }
        if (preg_match('/^\d{8}$|^\d{12,14}$/', trim($query))) {
            $payload['upc'] = trim($query);
        } else {
            $payload['query'] = trim($query);
        }

        $response = Http::acceptJson()
            ->withHeaders(['X-API-Key' => (string) config('services.discovery.api_key')])
            ->timeout(max(1, (int) config('services.discovery.timeout', 30)))
            ->post(rtrim((string) config('services.discovery.base_url'), '/').'/api/v1/search', $payload)
            ->throw();

        $this->diagnostics = $response->json('providers', []);
        foreach ($this->diagnostics as $provider) {
            if (($provider['status'] ?? '') === 'captcha_paused') { continue; }
            if (($provider['status'] ?? 'ok') !== 'ok') {
                $country = $provider['country'] ?? implode(', ', $countries);
                logger()->warning('Dostawca wyszukiwania ofert jest niedostępny ('.$country.'): '.self::failureLabel($provider['status']).'.', ['event' => 'search.provider_failed', 'provider' => $provider['provider'] ?? 'discovery', 'country' => $country, 'reason' => $provider['status']]);
            }
        }
        $paused = collect($this->diagnostics)->where('status', 'captcha_paused');
        if ($paused->isNotEmpty()) {
            logger()->info('Wstrzymano kolejne próby Google Shopping dla '.$paused->count().' krajów po wykryciu blokady. Korzystamy z pozostałych źródeł.',
                ['event' => 'search.provider_paused', 'provider' => 'discovery', 'countries' => $paused->pluck('country')->all(),
                    'retry_after_seconds' => $paused->max('retry_after_seconds')]);
        }
        $total = (int) $response->json('total_results', 0);
        $failed = collect($this->diagnostics)->contains(fn ($provider) => ($provider['status'] ?? 'ok') !== 'ok');
        $context = ['event' => 'search.provider_completed', 'provider' => 'discovery', 'countries' => $countries,
            'results' => $total, 'status' => $failed ? ($total > 0 ? 'partial' : 'unavailable') : 'ok'];
        if ($failed && $total === 0) {
            logger()->warning('Discovery nie mogło odczytać wyników. Nie oznacza to braku ofert produktu; korzystamy z pozostałych źródeł.', $context);
        } else {
            logger()->info('Discovery zwróciło '.$total.' ofert. Kraje: '.implode(', ', $countries).'.', $context);
        }

        // Interleave regions before the verification budget is applied, so a
        // single country's first page cannot hide every foreign result.
        $groups = collect($response->json('countries', []))->values();
        $offers = collect();
        $maximum = $groups->max(fn ($country) => count(data_get($country, 'results', []))) ?? 0;
        for ($index = 0; $index < $maximum; $index++) {
            foreach ($groups as $country) {
                if (isset($country['results'][$index])) {
                    $offers->push($country['results'][$index]);
                }
            }
        }
        return $offers
            ->map(function ($offer) use ($query) {
                $title = trim((string) data_get($offer, 'title'));
                $url = $this->canonicalUrl((string) data_get($offer, 'url'));
                if ($title === '' || $url === null || ! $this->matchesQuery($query, $title)) {
                    return null;
                }

                return [
                    'title' => $title,
                    'url' => $url,
                    'content' => trim((string) data_get($offer, 'store_name')),
                    'thumbnail' => data_get($offer, 'image_url'),
                ];
            })
            ->filter()
            ->unique('url')
            ->values();
    }

    protected function matchesQuery(string $query, string $title): bool
    {
        // UPC/EAN is searched by the provider but is rarely displayed in the title.
        // Cenowiec re-scrapes the selected page before accepting its price.
        if (preg_match('/^\d{8}$|^\d{12,14}$/', trim($query))) {
            return true;
        }

        return app(SearchOfferVerifier::class)->matchesQuery($query, $title);
    }

    protected function canonicalUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local')
            || preg_match('/(^|\.)google\.[a-z.]+$/', $host)
            || (filter_var($host, FILTER_VALIDATE_IP)
                && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        parse_str($parts['query'] ?? '', $parameters);
        $parameters = array_filter($parameters, fn ($key) => ! preg_match('/^(utm_|gclid$|fbclid$|gad_source$|ref$)/i', $key), ARRAY_FILTER_USE_KEY);
        $query = http_build_query($parameters);

        return strtolower($parts['scheme']).'://'.$host
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .$path.($query !== '' ? '?'.$query : '');
    }
}
