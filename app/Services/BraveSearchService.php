<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class BraveSearchService
{
    private const int FREE_MONTHLY_REQUESTS = 1000;

    // Country values accepted by the Brave Web Search API.
    private const array COUNTRIES = [
        'AR', 'AU', 'AT', 'BE', 'BR', 'CA', 'CL', 'DK', 'FI', 'FR', 'DE', 'GR', 'HK',
        'IN', 'ID', 'IT', 'JP', 'KR', 'MY', 'MX', 'NL', 'NZ', 'NO', 'CN', 'PL', 'PT',
        'PH', 'RU', 'SA', 'ZA', 'ES', 'SE', 'CH', 'TW', 'TR', 'GB', 'US', 'ALL',
    ];

    public static function isConfigured(): bool
    {
        return filled(config('services.brave.api_key'))
            && parse_url((string) config('services.brave.base_url'), PHP_URL_SCHEME) === 'https';
    }

    public static function monthlyLimit(): int
    {
        return max(0, min(self::FREE_MONTHLY_REQUESTS, (int) config('services.brave.monthly_limit')));
    }

    public static function supportsCountry(string $country): bool
    {
        return in_array($country, self::COUNTRIES, true);
    }

    /**
     * The caller reserves a request against the local monthly limit before calling Brave.
     *
     * @return array{status: string, candidates: array, limit?: int, remaining?: int, retry_after?: int}
     */
    public function search(string $query, string $country = 'ALL', ?string $language = null): array
    {
        $timeout = max(1, (int) config('services.brave.timeout'));
        $parameters = [
            'q' => Str::limit(Str::words(trim($query), 75, end: ''), 600, end: ''),
            'country' => $country,
            'count' => max(1, min(20, (int) config('services.brave.max_results'))),
            'result_filter' => 'web',
            'text_decorations' => 'false',
            'spellcheck' => 'false',
        ];
        if ($language !== null) {
            $parameters['search_lang'] = in_array($language, ['en-gb', 'pt-br', 'pt-pt', 'zh-hans', 'zh-hant'], true)
                ? $language
                : Str::before($language, '-');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-Subscription-Token' => (string) config('services.brave.api_key')])
                ->withoutRedirecting()
                ->connectTimeout($timeout)
                ->timeout($timeout)
                ->get(rtrim((string) config('services.brave.base_url'), '/').'/res/v1/web/search', $parameters);
        } catch (ConnectionException) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        $limit = $this->headerNumber($response->header('X-RateLimit-Limit'), 1);
        $remaining = $this->headerNumber($response->header('X-RateLimit-Remaining'), 1);
        $quota = $limit > 0 && $remaining !== null ? ['limit' => $limit, 'remaining' => $remaining] : [];
        if (! $response->successful()) {
            $code = $response->json('error.code');
            $status = match (true) {
                $response->status() === 402, $code === 'QUOTA_LIMITED', ($quota['remaining'] ?? null) === 0 => 'quota_exhausted',
                $response->status() === 429 => 'rate_limited',
                default => 'unavailable',
            };

            return ['status' => $status, 'candidates' => [], 'retry_after' => max(1, $this->headerNumber($response->header('X-RateLimit-Reset'), 0) ?? 1)] + $quota;
        }

        $web = $response->json('web.results', []);
        if (! is_array($web)) {
            return ['status' => 'unavailable', 'candidates' => []] + $quota;
        }
        $candidates = collect($web)
            ->filter(fn ($row): bool => is_array($row) && is_string($row['url'] ?? null) && is_string($row['title'] ?? null))
            ->map(fn (array $row): array => [
                'title' => trim($row['title']),
                'url' => $row['url'],
                'content' => is_string($row['description'] ?? null) ? $row['description'] : '',
            ])->values()->all();

        return ['status' => 'ok', 'candidates' => $candidates] + $quota;
    }

    private function headerNumber(?string $header, int $position): ?int
    {
        $parts = explode(',', $header ?? '');
        $number = filter_var(trim($parts[$position] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $number === false ? null : $number;
    }
}
