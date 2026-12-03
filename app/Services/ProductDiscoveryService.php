<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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
            && filled(config('services.discovery.api_key'))
            && filled(config('services.discovery.countries'));
    }

    public function search(string $query): Collection
    {
        $this->diagnostics = [];
        if (! self::isEnabled()) {
            return collect();
        }

        $countries = array_values(array_filter(array_map(
            fn ($country) => strtoupper(trim($country)),
            explode(',', (string) config('services.discovery.countries'))
        )));
        if ($countries === []) {
            return collect();
        }

        $payload = [
            'countries' => $countries,
            'max_results' => max(1, min(100, (int) config('services.discovery.max_results', 30))),
        ];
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
            if (($provider['status'] ?? 'ok') !== 'ok') {
                logger()->warning('Dostawca wyszukiwania ofert jest niedostępny: '.self::failureLabel($provider['status']).'.', ['event' => 'search.provider_failed', 'provider' => $provider['provider'] ?? 'discovery', 'reason' => $provider['status']]);
            }
        }
        logger()->info('Discovery zwrócił '.(int) $response->json('total_results', 0).' ofert.', ['event' => 'search.provider_completed', 'provider' => 'discovery', 'results' => $response->json('total_results', 0)]);

        return collect($response->json('countries', []))
            ->flatMap(fn ($country) => data_get($country, 'results', []))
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

        $query = Str::lower($query);
        $title = Str::lower($title);
        preg_match_all('/\d+\s*(?:ml|kg|gb|tb|cm|mm|g|l)\b/u', $query, $variants);
        foreach ($variants[0] as $variant) {
            $pattern = '/'.preg_quote(preg_replace('/\s+/', '', $variant), '/').'/u';
            if (! preg_match($pattern, preg_replace('/\s+/', '', $title))) {
                return false;
            }
        }

        foreach (['max', 'ultra', 'plus', 'mini', 'lite', 'elixir'] as $modifier) {
            $queryHasModifier = preg_match('/\b'. $modifier .'\b/u', $query) === 1;
            $titleHasModifier = preg_match('/\b'. $modifier .'\b/u', $title) === 1;
            if ($queryHasModifier !== $titleHasModifier) {
                return false;
            }
        }

        preg_match_all('/[\p{L}\p{N}]{3,}/u', $query, $queryTokens);
        $tokens = array_unique($queryTokens[0]);
        if ($tokens === []) {
            return true;
        }

        $matched = count(array_filter($tokens, fn ($token) => str_contains($title, $token)));

        return $matched / count($tokens) >= 0.75;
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
