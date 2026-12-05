<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SearchFallbackService
{
    private const array PROVIDERS = ['brave', 'tavily'];

    public static function providers(): array
    {
        $order = array_map(fn (string $provider): string => strtolower(trim($provider)), explode(',', (string) config('services.search_fallback.order')));

        return array_values(array_unique(array_merge(array_intersect($order, self::PROVIDERS), self::PROVIDERS)));
    }

    public static function canSearch(): bool
    {
        return self::configurationStatus('brave') === null || self::configurationStatus('tavily') === null;
    }

    private static function configurationStatus(string $provider): ?string
    {
        return match ($provider) {
            'brave' => match (true) {
                ! BraveSearchService::isConfigured() => 'not_configured',
                BraveSearchService::monthlyLimit() === 0 => 'disabled',
                default => null,
            },
            'tavily' => TavilySearchService::isEnabled() ? null : 'not_configured',
            default => 'not_configured',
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

    private function blockingStatus(string $provider, ?object $usage, Carbon $now): ?string
    {
        if ($provider === 'brave' && ($usage->requests ?? 0) >= BraveSearchService::monthlyLimit()) {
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

        $now = now('UTC');
        $period = $now->format('Y-m');
        $usage = $this->usage($period)->where('provider', $provider);
        $blocked = DB::transaction(function () use ($provider, $period, $usage, $now): ?string {
            DB::table('search_fallback_usage')->insertOrIgnore(['provider' => $provider, 'period' => $period]);
            $current = (clone $usage)->lockForUpdate()->first();
            $status = $this->blockingStatus($provider, $current, $now);
            if ($status === null && $provider === 'brave') {
                $usage->increment('requests');
            }

            return $status;
        }, attempts: 3);
        if ($blocked !== null) {
            return ['status' => $blocked, 'candidates' => []];
        }

        $result = $provider === 'brave'
            ? app(BraveSearchService::class)->search($query, $country, $language)
            : app(TavilySearchService::class)->search($query, $country, $language);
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

        return ['status' => $result['status'], 'candidates' => $result['candidates']];
    }

    private function quotaRetryAt(string $provider, Carbon $now): int
    {
        // Tavily documents a reset on the first day without specifying a time zone.
        return $provider === 'tavily' && $now->day === 1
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
            $blocked = $configuration ?? $this->blockingStatus($provider, $current, $now);
            $status = $blocked ?? ($current->status ?? 'unchecked');
            $limit = $provider === 'brave' ? BraveSearchService::monthlyLimit() : ($current->remote_limit ?? null);
            $remaining = $provider === 'brave' ? max(0, $limit - ($current->requests ?? 0)) : ($current->remote_remaining ?? null);
            if ($blocked === 'quota_exhausted') {
                $remaining = 0;
            }
            $statuses[$provider] = [
                'status' => $status,
                'limit' => $limit,
                'remaining' => $remaining,
                'renewal_at' => $configuration === null && $status !== 'requires_free_plan' ? $renewalAt : null,
                'retry_at' => match ($blocked) {
                    'quota_exhausted' => $provider === 'brave' ? $renewalAt : $current->retry_at,
                    'rate_limited', 'requires_free_plan', 'unavailable' => $current->retry_at ?? null,
                    default => null,
                },
            ];
        }

        return $statuses;
    }
}
