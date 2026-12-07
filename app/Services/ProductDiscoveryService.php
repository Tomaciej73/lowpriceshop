<?php

namespace App\Services;

use App\Services\Localization\UiMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Intl\Currencies;

class ProductDiscoveryService
{
    public array $diagnostics = [];

    public static function failureLabel(string $reason): string
    {
        return UiMessage::render(self::failureMessage($reason));
    }

    public static function failureMessage(string $reason): array
    {
        return UiMessage::token(match ($reason) {
            'captcha' => 'Google requires CAPTCHA verification',
            'captcha_paused' => 'Google Shopping is temporarily paused after a verification challenge',
            'verification_required' => 'Google requires confirmation in the operator browser',
            'session_unreadable' => 'The saved Google session cannot be read. Check file permissions and session format',
            'session_paused' => 'Google Shopping is paused until its saved session can be read',
            'timeout' => 'the search provider exceeded its time limit',
            'rate_limited' => 'the search provider is rate limiting requests',
            'provider_access_denied' => 'the search provider rejected its API key or permissions',
            'provider_not_configured' => 'the offer search API is not configured',
            'requires_free_plan' => 'SerpApi requires a renewable free plan without extra credits',
            'quota_exhausted' => 'the monthly free search allowance has been exhausted',
            default => 'the search provider is unavailable',
        });
    }

    public static function isEnabled(): bool
    {
        return (bool) config('services.discovery.enabled')
            && filled(config('services.discovery.base_url'))
            && filled(config('services.discovery.api_key'));
    }

    public function serpApiStatus(): array
    {
        $status = ['status' => 'unavailable', 'limit' => null, 'remaining' => null, 'renewal_at' => null, 'retry_at' => null];
        if (! self::isEnabled()) {
            $status['status'] = config('services.discovery.enabled') ? 'not_configured' : 'discovery_disabled';

            return $status;
        }

        $url = rtrim((string) config('services.discovery.base_url'), '/').'/api/v1/providers/serpapi';
        $apiKey = (string) config('services.discovery.api_key');
        $cacheKey = 'discovery:serpapi-status:'.hash('sha256', $url.'|'.$apiKey);

        return Cache::remember($cacheKey, now()->addMinute(), function () use ($url, $apiKey, $status): array {
            try {
                $response = Http::acceptJson()
                    ->withHeaders(['X-API-Key' => $apiKey])
                    ->withoutRedirecting()
                    ->timeout(4)
                    ->get($url);
            } catch (ConnectionException) {
                return $status;
            }

            if (! $response->successful()) {
                $status['status'] = $response->notFound() ? 'discovery_update_required' : 'unavailable';

                return $status;
            }

            $status['status'] = $response->json('status', 'unavailable');
            $status['limit'] = $response->json('limit');
            $status['remaining'] = $response->json('remaining');
            $status['renewal_date'] = $response->json('renewal_date');

            return $status;
        });
    }

    public function search(string $query, ?SearchPreferences $preferences = null, array $identity = []): Collection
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
        $query = trim($query);
        if (SearchOfferVerifier::isGtin($query)) {
            $payload['upc'] = $query;
        } elseif (SearchOfferVerifier::isPartNumberQuery($query)) {
            $payload['part_number'] = $query;
        } else {
            $payload['query'] = $query;
            foreach (['upc', 'part_number'] as $field) {
                if (filled($identity[$field] ?? null)) {
                    $payload[$field] = $identity[$field];
                }
            }
        }

        $response = Http::acceptJson()
            ->withHeaders(['X-API-Key' => (string) config('services.discovery.api_key')])
            ->timeout(max(1, (int) config('services.discovery.timeout', 30)))
            ->post(rtrim((string) config('services.discovery.base_url'), '/').'/api/v1/search', $payload)
            ->throw();

        $this->diagnostics = $response->json('providers', []);
        foreach ($this->diagnostics as $provider) {
            if (in_array($provider['status'] ?? '', ['captcha_paused', 'session_paused'], true)) {
                continue;
            }
            if (($provider['status'] ?? 'ok') !== 'ok') {
                $country = $provider['country'] ?? implode(', ', $countries);
                logger()->warning('Dostawca wyszukiwania ofert jest niedostępny ('.$country.'): '.self::failureLabel($provider['status']).'.', ['event' => 'search.provider_failed', 'provider' => $provider['provider'] ?? 'discovery', 'country' => $country, 'reason' => $provider['status']]);
            }
        }
        $paused = collect($this->diagnostics)->whereIn('status', ['captcha_paused', 'session_paused']);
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
        $providers = collect($this->diagnostics)->where('status', 'ok')->keyBy('country');
        $readAt = now()->toIso8601String();
        $offers = collect();
        $maximum = $groups->max(fn ($country) => count(data_get($country, 'results', []))) ?? 0;
        for ($index = 0; $index < $maximum; $index++) {
            foreach ($groups as $country) {
                if (isset($country['results'][$index])) {
                    $offers->push([
                        'offer' => $country['results'][$index],
                        'country' => data_get($country, 'country_code'),
                    ]);
                }
            }
        }

        return $offers
            ->map(function (array $candidate) use ($query, $providers, $readAt, $identity) {
                $offer = $candidate['offer'];
                $country = $candidate['country'];
                $title = trim((string) data_get($offer, 'title'));
                $url = $this->canonicalUrl((string) data_get($offer, 'url'));
                if ($title === '' || $url === null || ($identity === [] && ! $this->matchesQuery($query, $title))) {
                    return null;
                }

                $result = [
                    'title' => $title,
                    'url' => $url,
                    'content' => trim((string) data_get($offer, 'store_name')),
                    'thumbnail' => data_get($offer, 'image_url'),
                ];
                $price = data_get($offer, 'price');
                $currency = data_get($offer, 'currency');
                $currency = is_string($currency) ? strtoupper(trim($currency)) : '';
                if (is_numeric($price) && is_finite((float) $price) && (float) $price > 0 && Currencies::exists($currency)) {
                    $result['discovery_quote'] = [
                        'price' => (float) $price,
                        'currency' => $currency,
                        'source' => match (data_get($providers->get($country), 'provider')) {
                            'serper' => 'Serper',
                            'serpapi' => 'SerpAPI',
                            default => 'Discovery',
                        },
                        'country' => $country,
                        'read_at' => $readAt,
                    ];
                }

                return $result;
            })
            ->filter()
            ->unique('url')
            ->values();
    }

    protected function matchesQuery(string $query, string $title): bool
    {
        // The shop's title may omit the exact GTIN or manufacturer part number.
        // Verification checks the code from the actual product data.
        if (SearchOfferVerifier::isGtin($query) || SearchOfferVerifier::isPartNumberQuery($query)) {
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

        return OfferUrl::isPage($url) ? OfferUrl::normalize($url) : null;
    }
}
