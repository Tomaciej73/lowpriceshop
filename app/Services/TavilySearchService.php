<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TavilySearchService
{
    public static function isEnabled(): bool
    {
        return filled(config('services.tavily.api_key'))
            && parse_url((string) config('services.tavily.base_url'), PHP_URL_SCHEME) === 'https';
    }

    /**
     * @return array{status: string, candidates: array<int, array{title: string, url: string, content: string}>}
     */
    public function search(string $query): array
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

        try {
            $usage = (clone $client)->get($baseUrl.'/usage')->throw()->json();
            $plan = strtolower(trim((string) data_get($usage, 'account.current_plan')));
            if ($plan === '') {
                return ['status' => 'unavailable', 'candidates' => []];
            }
            if (! in_array($plan, ['researcher', 'free'], true)
                || ! in_array(data_get($usage, 'account.paygo_limit'), [null, 0, '0'], true)
                || (int) data_get($usage, 'account.paygo_usage') !== 0) {
                return ['status' => 'requires_free_plan', 'candidates' => []];
            }

            $used = filter_var(data_get($usage, 'account.plan_usage'), FILTER_VALIDATE_INT);
            $limit = filter_var(data_get($usage, 'account.plan_limit'), FILTER_VALIDATE_INT);
            if ($used === false || $used < 0 || ! $limit || $limit < 0) {
                return ['status' => 'unavailable', 'candidates' => []];
            }
            if ($used >= $limit) {
                return ['status' => 'quota_exhausted', 'candidates' => []];
            }

            $results = $client->post($baseUrl.'/search', [
                'query' => Str::limit(trim($query), 400, end: ''),
                'search_depth' => 'basic',
                'auto_parameters' => false,
                'include_answer' => false,
                'include_raw_content' => false,
                'max_results' => max(1, min(20, (int) config('services.tavily.max_results'))),
            ])->throw()->json('results');

            if (! is_array($results)) {
                return ['status' => 'unavailable', 'candidates' => []];
            }

            $candidates = collect($results)
                ->filter(fn ($row): bool => is_array($row) && is_string($row['url'] ?? null) && is_string($row['title'] ?? null))
                ->map(fn (array $row): array => [
                    'title' => trim($row['title']),
                    'url' => $row['url'],
                    'content' => is_string($row['content'] ?? null) ? $row['content'] : '',
                ])->values()->all();

            return ['status' => 'ok', 'candidates' => $candidates];
        } catch (RequestException|ConnectionException $error) {
            $status = $error instanceof RequestException ? $error->response->status() : null;
            logger()->warning('Nie udało się pobrać wyników z zapasowej wyszukiwarki.', ['provider' => 'tavily', 'http_status' => $status]);

            return ['status' => $status === 432 ? 'quota_exhausted' : 'unavailable', 'candidates' => []];
        }
    }
}
