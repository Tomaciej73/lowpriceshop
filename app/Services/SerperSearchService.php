<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class SerperSearchService
{
    private const int FREE_STARTER_REQUESTS = 2500;

    public static function isConfigured(): bool
    {
        return filled(config('services.serper.api_key'))
            && parse_url((string) config('services.serper.shopping_url'), PHP_URL_SCHEME) === 'https';
    }

    public static function starterLimit(): int
    {
        return max(0, min(self::FREE_STARTER_REQUESTS, (int) config('services.serper.starter_limit')));
    }

    /** The caller reserves a request against the one-time starter allowance. */
    public function search(string $query, string $country, ?string $language): array
    {
        $market = $country === 'ALL' ? null : (SearchPreferences::countryMetadata()[$country] ?? null);
        $timeout = max(1, (int) config('services.serper.timeout'));
        $maximum = max(1, min(100, (int) config('services.serper.max_results')));
        $parameters = [
            'q' => Str::limit(trim($query), 400, end: ''),
            'num' => $maximum,
        ];
        if ($market !== null) {
            $parameters['gl'] = $market['gl'];
        }
        if ($language !== null || $market !== null) {
            $parameters['hl'] = $language === null ? $market['hl'] : Str::before($language, '-');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-API-KEY' => (string) config('services.serper.api_key')])
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout)
                ->post((string) config('services.serper.shopping_url'), $parameters);
        } catch (ConnectionException) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        if (! $response->successful()) {
            $status = match ($response->status()) {
                401, 403 => 'credentials_rejected',
                402 => 'quota_exhausted',
                429 => 'rate_limited',
                default => 'unavailable',
            };
            $retryAfter = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return ['status' => $status, 'candidates' => []]
                + ($retryAfter === false ? [] : ['retry_after' => $retryAfter]);
        }

        $results = $response->json('shopping');
        if (! is_array($results)) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        $candidates = collect($results)
            ->filter(fn ($row): bool => is_array($row) && is_string($row['link'] ?? null) && is_string($row['title'] ?? null))
            ->take($maximum)
            ->map(fn (array $row): array => [
                'title' => trim($row['title']),
                'url' => $row['link'],
                'content' => is_string($row['price'] ?? null) ? $row['price'] : '',
            ])->values()->all();

        return ['status' => 'ok', 'candidates' => $candidates];
    }
}
