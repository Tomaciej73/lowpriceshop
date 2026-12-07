<?php

namespace App\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SearchFallbackService
{
    private const array PROVIDERS = [
        'brave' => BraveSearchService::class,
        'tavily' => TavilySearchService::class,
        'exa' => ExaSearchService::class,
        'grok' => GrokSearchService::class,
    ];

    public static function providers(): array
    {
        $order = array_map(fn (string $provider): string => strtolower(trim($provider)), explode(',', (string) config('services.search_fallback.order')));
        $providers = array_keys(self::PROVIDERS);

        return array_values(array_unique(array_merge(array_intersect($order, $providers), $providers)));
    }

    public static function canSearch(): bool
    {
        foreach (array_keys(self::PROVIDERS) as $provider) {
            if (self::configurationStatus($provider) === null) {
                return true;
            }
        }

        return false;
    }

    private static function configurationStatus(string $provider): ?string
    {
        $configured = match ($provider) {
            'brave' => BraveSearchService::isConfigured(),
            'tavily' => TavilySearchService::isEnabled(),
            'exa' => ExaSearchService::isConfigured(),
            'grok' => GrokSearchService::isConfigured(),
            default => false,
        };

        return match (true) {
            ! $configured => 'not_configured',
            self::monthlyLimit($provider) === 0 => 'disabled',
            default => null,
        };
    }

    private static function monthlyLimit(string $provider): ?int
    {
        return match ($provider) {
            'brave' => BraveSearchService::monthlyLimit(),
            'exa' => ExaSearchService::monthlyLimit(),
            'grok' => max(0, (int) config('services.grok.monthly_limit')),
            default => null,
        };
    }

    public function isConfigured(string $provider): bool
    {
        return self::configurationStatus($provider) === null;
    }

    private function usage(string $period): Builder
    {
        return DB::table('search_fallback_usage')->where('period', $period);
    }

    private function blockingStatus(?int $monthlyLimit, ?object $usage, Carbon $now): ?string
    {
        if ($monthlyLimit !== null && ($usage->requests ?? 0) >= $monthlyLimit) {
            return 'quota_exhausted';
        }

        return ($usage->retry_at ?? 0) > $now->timestamp ? $usage->status : null;
    }

    /**
     * @return array{status: string, candidates: array}
     */
    public function search(string $provider, string $query, string $country = 'ALL', ?string $language = null): array
    {
        if ($status = self::configurationStatus($provider)) {
            return ['status' => $status, 'candidates' => []];
        }
        if (blank($query)) {
            return ['status' => 'unavailable', 'candidates' => []];
        }
        if ($provider === 'brave' && ! BraveSearchService::supportsCountry($country)) {
            return ['status' => 'unsupported_country', 'candidates' => []];
        }

        return $this->request($provider, fn (): array => app(self::PROVIDERS[$provider])->search($query, $country, $language));
    }

    /** Reserve a request against the same budget for search and page extraction. */
    public function request(string $provider, Closure $send): array
    {
        if ($status = self::configurationStatus($provider)) {
            return ['status' => $status, 'candidates' => []];
        }

        $now = now('UTC');
        $period = $now->format('Y-m');
        $usage = $this->usage($period)->where('provider', $provider);
        $monthlyLimit = self::monthlyLimit($provider);
        $blocked = DB::transaction(function () use ($provider, $period, $usage, $now, $monthlyLimit): ?string {
            DB::table('search_fallback_usage')->insertOrIgnore(['provider' => $provider, 'period' => $period]);
            $current = (clone $usage)->lockForUpdate()->first();
            $status = $this->blockingStatus($monthlyLimit, $current, $now);
            if ($status === null && $monthlyLimit !== null) {
                $usage->increment('requests');
            }

            return $status;
        }, attempts: 3);
        if ($blocked !== null) {
            return ['status' => $blocked, 'candidates' => []];
        }

        $result = $send();
        $status = ($result['remaining'] ?? null) === 0 ? 'quota_exhausted' : $result['status'];
        $retryAt = match ($status) {
            'ok' => null,
            'quota_exhausted' => $this->quotaRetryAt($provider, $now),
            default => now('UTC')->timestamp + max(1, min(300, $result['retry_after'] ?? (int) config('services.search_fallback.retry_delay'))),
        };

        // A slower concurrent response must not reopen an exhausted quota.
        $update = [
            'status' => $status,
            'retry_at' => $retryAt,
        ];
        if (isset($result['limit'], $result['remaining'])) {
            $update['remote_limit'] = $result['limit'];
            $update['remote_remaining'] = $result['remaining'];
        }
        $usage->where(fn (Builder $row) => $row->where('status', '!=', 'quota_exhausted')
            ->orWhere('retry_at', '<=', $now->timestamp))->update($update);

        return $result;
    }

    private function quotaRetryAt(string $provider, Carbon $now): int
    {
        // Tavily and Exa document the reset day without specifying a time zone.
        return in_array($provider, ['tavily', 'exa'], true) && $now->day === 1
            ? $now->copy()->addHour()->timestamp
            : $this->nextMonthlyRenewal($now);
    }

    private function nextMonthlyRenewal(Carbon $now): int
    {
        return $now->copy()->addMonthNoOverflow()->startOfMonth()->timestamp;
    }

    public function statuses(): array
    {
        $now = now('UTC');
        $renewalAt = $this->nextMonthlyRenewal($now);
        $usage = $this->usage($now->format('Y-m'))->get()->keyBy('provider');
        $statuses = [];
        foreach (self::providers() as $provider) {
            $current = $usage->get($provider);
            $configuration = self::configurationStatus($provider);
            $monthlyLimit = self::monthlyLimit($provider);
            $blocked = $configuration ?? $this->blockingStatus($monthlyLimit, $current, $now);
            $status = $blocked ?? ($current->status ?? 'unchecked');
            $limit = $monthlyLimit ?? $current->remote_limit ?? null;
            $remaining = $monthlyLimit !== null ? max(0, $monthlyLimit - ($current->requests ?? 0)) : ($current->remote_remaining ?? null);
            $exhaustedLocalLimit = $monthlyLimit !== null && ($current->requests ?? 0) >= $monthlyLimit;
            if ($blocked === 'quota_exhausted') {
                $remaining = 0;
            }
            $statuses[$provider] = [
                'status' => $status,
                'limit' => $limit,
                'remaining' => $remaining,
                'renewal_at' => $configuration === null && $status !== 'requires_free_plan' ? $renewalAt : null,
                'retry_at' => match ($blocked) {
                    'quota_exhausted' => $exhaustedLocalLimit ? $renewalAt : ($current->retry_at ?? $renewalAt),
                    'rate_limited', 'requires_free_plan', 'unavailable' => $current->retry_at ?? null,
                    default => null,
                },
            ];
        }

        return $statuses;
    }
}
