<?php

namespace App\Services\Accounts;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AccountRateLimiter
{
    public function keys(string $scope, ?string $email = null, ?int $userId = null): array
    {
        $keys = [$scope.':ip:'.hash('sha256', (string) request()->ip())];
        if ($email !== null) {
            $keys[] = $scope.':email:'.hash_hmac('sha256', AccountRules::email($email), (string) config('app.key'));
        }
        if ($userId !== null) {
            $keys[] = $scope.':account:'.$userId;
        }

        return array_map(fn (string $key): string => 'account-security:'.$key, $keys);
    }

    public function consume(string $scope, int $maximum, ?string $email = null, ?int $userId = null, string $field = 'email'): void
    {
        foreach ($this->keys($scope, $email, $userId) as $key) {
            $this->ensureAllowedKey($key, $maximum, $field);
            if (RateLimiter::hit($key, config('account_security.limits.window')) > $maximum) {
                $this->block($key, $field);
            }
        }
    }

    public function ensureLoginAllowed(string $email): void
    {
        foreach ($this->keys('login-failure', $email) as $key) {
            $this->ensureAllowedKey($key, config('account_security.limits.login'), 'data.email');
        }
    }

    public function loginFailed(string $email): void
    {
        foreach ($this->keys('login-failure', $email) as $key) {
            RateLimiter::hit($key, config('account_security.limits.window'));
        }
    }

    public function loginSucceeded(string $email): void
    {
        foreach ($this->keys('login-failure', $email) as $key) {
            RateLimiter::clear($key);
            Cache::forget($key.':blocked');
        }
    }

    private function ensureAllowedKey(string $key, int $maximum, string $field): void
    {
        $blockedUntil = (int) Cache::get($key.':blocked', 0);
        if ($blockedUntil > time()) {
            $this->reject($blockedUntil - time(), $field);
        }
        if (RateLimiter::tooManyAttempts($key, $maximum)) {
            $this->block($key, $field);
        }
    }

    private function block(string $key, string $field): never
    {
        $seconds = config('account_security.limits.block');
        Cache::add($key.':blocked', time() + $seconds, $seconds);
        $this->reject($seconds, $field);
    }

    private function reject(int $seconds, string $field): never
    {
        \Illuminate\Support\Facades\Log::warning('Zablokowano operację konta po przekroczeniu limitu prób.', ['event' => 'account.rate_limited', 'actor_id' => auth()->id(), 'retry_after_seconds' => $seconds]);
        throw ValidationException::withMessages([$field => __('Too many attempts. Try again in :seconds seconds.', ['seconds' => $seconds])]);
    }
}
