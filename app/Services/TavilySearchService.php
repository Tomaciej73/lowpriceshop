<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Intl\Countries;

class TavilySearchService
{
    public static function isEnabled(): bool
    {
        return filled(config('services.tavily.api_key'))
            && parse_url((string) config('services.tavily.base_url'), PHP_URL_SCHEME) === 'https';
    }

    /**
     * @return array{status: string, candidates: array, limit?: int, remaining?: int, retry_after?: int}
     */
    public function search(string $query, string $country = 'ALL', ?string $language = null): array
    {
        if (! self::isEnabled() || blank($query)) {
            return ['status' => 'unavailable', 'candidates' => []];
        }

        $baseUrl = rtrim((string) config('services.tavily.base_url'), '/');
        $timeout = max(1, (int) config('services.tavily.timeout'));
        $client = Http::acceptJson()
            ->withToken((string) config('services.tavily.api_key'))
            ->withoutRedirecting()
            ->connectTimeout($timeout)
            ->timeout($timeout);

        $quota = [];
        try {
            $usage = (clone $client)->get($baseUrl.'/usage')->throw()->json();
            $account = data_get($usage, 'account');
            $plan = strtolower(trim((string) data_get($account, 'current_plan')));
            if ($plan === '' || ! is_array($account) || ! array_key_exists('paygo_limit', $account)) {
                return ['status' => 'unavailable', 'candidates' => []];
            }
            if (! in_array($plan, ['researcher', 'free'], true)
                || ! in_array($account['paygo_limit'], [null, 0, '0'], true)
                || ! in_array($account['paygo_usage'] ?? null, [0, '0'], true)) {
                return ['status' => 'requires_free_plan', 'candidates' => []];
            }

            $used = filter_var($account['plan_usage'] ?? null, FILTER_VALIDATE_INT);
            $limit = filter_var($account['plan_limit'] ?? null, FILTER_VALIDATE_INT);
            if ($used === false || $used < 0 || ! $limit || $limit < 0) {
                return ['status' => 'unavailable', 'candidates' => []];
            }

            $remaining = $limit - $used;
            $keyLimit = filter_var(data_get($usage, 'key.limit'), FILTER_VALIDATE_INT);
            if ($keyLimit !== false && $keyLimit >= 0) {
                $keyUsed = filter_var(data_get($usage, 'key.usage'), FILTER_VALIDATE_INT);
                if ($keyUsed === false || $keyUsed < 0) {
                    return ['status' => 'unavailable', 'candidates' => []];
                }
                if ($keyLimit - $keyUsed < $remaining) {
                    $remaining = $keyLimit - $keyUsed;
                    $limit = $keyLimit;
                }
            }
            $quota = ['limit' => $limit, 'remaining' => max(0, $remaining)];
            if ($remaining <= 0) {
                return ['status' => 'quota_exhausted', 'candidates' => []] + $quota;
            }

            $parameters = [
                'query' => Str::limit(trim($query), 400, end: ''),
                'search_depth' => 'basic',
                'auto_parameters' => false,
                'include_answer' => false,
                'include_raw_content' => false,
                'max_results' => max(1, min(20, (int) config('services.tavily.max_results'))),
            ];
            if ($country !== 'ALL') {
                $parameters['country'] = Str::lower(Countries::getName($country, 'en'));
                $parameters['topic'] = 'general';
            }
            if ($language !== null) {
                $parameters['language'] = Str::before($language, '-');
                $parameters['filter_by_language'] = true;
            }
            $results = $client->post($baseUrl.'/search', $parameters)->throw()->json('results');

            $quota['remaining']--;
            if (! is_array($results)) {
                return ['status' => 'unavailable', 'candidates' => []] + $quota;
            }

            $candidates = collect($results)
                ->filter(fn ($row): bool => is_array($row) && is_string($row['url'] ?? null) && is_string($row['title'] ?? null))
                ->map(fn (array $row): array => [
                    'title' => trim($row['title']),
                    'url' => $row['url'],
                    'content' => is_string($row['content'] ?? null) ? $row['content'] : '',
                ])->values()->all();

            return ['status' => 'ok', 'candidates' => $candidates] + $quota;
        } catch (RequestException|ConnectionException $error) {
            $response = $error instanceof RequestException ? $error->response : null;
            $status = match ($response?->status()) {
                432, 433 => 'quota_exhausted',
                429 => 'rate_limited',
                default => 'unavailable',
            };
            if ($status === 'quota_exhausted' && $quota !== []) {
                $quota['remaining'] = 0;
            }
            $retryAfter = filter_var($response?->header('Retry-After'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return ['status' => $status, 'candidates' => []] + $quota
                + ($retryAfter === false ? [] : ['retry_after' => $retryAfter]);
        }
    }
}
