<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Intl\Languages;

class ExaSearchService
{
    // Starter provides $10 a month. Lite costs $4 per 1,000 requests with up to 10 results.
    private const int FREE_MONTHLY_REQUESTS = 2500;

    public static function isConfigured(): bool
    {
        return filled(config('services.exa.api_key'))
            && parse_url((string) config('services.exa.base_url'), PHP_URL_SCHEME) === 'https';
    }

    public static function monthlyLimit(): int
    {
        return max(0, min(self::FREE_MONTHLY_REQUESTS, (int) config('services.exa.monthly_limit')));
    }

    /** @return array{status: string, candidates: array, retry_after?: int} */
    public function search(string $query, string $country = 'ALL', ?string $language = null): array
    {
        $timeout = max(1, (int) config('services.exa.timeout'));
        $parameters = [
            'query' => Str::limit(trim($query), 600, end: ''),
            'type' => 'lite',
            'numResults' => max(1, min(10, (int) config('services.exa.max_results'))),
            'objective' => 'Find direct pages for the exact product on retailer websites.',
            'contents' => ['highlights' => ['maxCharacters' => 1000]],
        ];
        if ($country !== 'ALL') {
            $parameters['userLocation'] = $country;
        }
        $language = Str::before($language ?? '', '-');
        if (Languages::exists($language)) {
            $parameters['objective'] .= ' Prefer pages written in '.Languages::getName($language, 'en').'.';
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-api-key' => (string) config('services.exa.api_key')])
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout)
                ->post(rtrim((string) config('services.exa.base_url'), '/').'/search', $parameters);
        } catch (ConnectionException) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        if (! $response->successful()) {
            $status = match ($response->status()) {
                402 => 'quota_exhausted',
                429 => 'rate_limited',
                default => 'unavailable',
            };
            $retryAfter = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return ['status' => $status, 'candidates' => []] + ($retryAfter === false ? [] : ['retry_after' => $retryAfter]);
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        $candidates = collect($results)
            ->filter(fn ($row): bool => is_array($row) && is_string($row['url'] ?? null) && is_string($row['title'] ?? null))
            ->map(fn (array $row): array => [
                'url' => $row['url'], 'title' => trim($row['title']),
                'content' => implode("\n", array_filter((array) ($row['highlights'] ?? []), is_string(...))),
            ])
            ->values()->all();

        return ['status' => 'ok', 'candidates' => $candidates];
    }

    /** The caller validates the public URL and reserves a request before extraction. */
    public function readOffer(string $url): array
    {
        $timeout = max(1, (int) config('services.exa.timeout'));
        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-api-key' => (string) config('services.exa.api_key')])
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout + 2)
                ->post(rtrim((string) config('services.exa.base_url'), '/').'/contents', [
                    'urls' => [$url],
                    'text' => ['maxCharacters' => 10000],
                    'maxAgeHours' => 0,
                    'livecrawlTimeout' => min(90000, $timeout * 1000),
                ]);
        } catch (ConnectionException) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        if (! $response->successful()) {
            return ['status' => match ($response->status()) {
                402 => 'quota_exhausted',
                429 => 'rate_limited',
                default => 'unavailable',
            }, 'candidates' => []];
        }

        $page = $response->json('results.0');
        $status = $response->json('statuses.0.status');
        $source = $response->json('statuses.0.source');
        $sameUrl = is_string(data_get($page, 'url')) && OfferUrl::normalize($page['url']) === OfferUrl::normalize($url);

        return ['status' => 'ok', 'candidates' => []] + ($sameUrl && $status === 'success' && $source === 'crawled'
            ? ['page' => $page] : []);
    }
}
