<?php

namespace App\Services\Accounts;

use App\Models\AccountChallenge;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use SensitiveParameter;

class AccountSecurity
{
    public const PENDING_USER = 'account.pending_user';
    public const PENDING_VERSION = 'account.pending_version';
    public const VERIFY_TOKEN = 'account.verification_token';
    public const RESET_TOKEN = 'account.reset_token';

    public function __construct(protected AccountMailOutbox $outbox) {}

    public function rememberPending(User $user): void
    {
        session()->regenerate();
        session()->put(self::PENDING_USER, $user->id);
        session()->put(self::PENDING_VERSION, (int) $user->auth_version);
    }

    public function pendingUser(): ?User
    {
        $user = auth()->user() ?? User::find(session(self::PENDING_USER));
        if (! $user || ($user->hasVerifiedEmail() && ! $user->pending_email)) {
            return null;
        }
        if (! auth()->check() && (int) session(self::PENDING_VERSION, -1) !== (int) $user->auth_version) {
            return null;
        }

        return $user;
    }

    public function issue(User $user, string $purpose): int
    {
        $this->outbox->ensureMailAvailable();

        return DB::transaction(function () use ($user, $purpose): int {
            $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $previous = AccountChallenge::where('user_id', $user->id)->where('purpose', $purpose)->first();
            $cooldownUntil = $previous?->sent_at->copy()->addSeconds(config('account_security.resend_seconds'));
            if ($cooldownUntil?->isFuture()) {
                return (int) ceil(now()->diffInSeconds($cooldownUntil));
            }
            $length = config('account_security.code_length');
            if ($length < 6 || $length > 8) {
                throw new RuntimeException('Skonfiguruj długość kodu e-mail w zakresie od 6 do 8 cyfr.');
            }
            $minutes = config($purpose === AccountChallenge::VERIFY ? 'account_security.verification_minutes' : 'account_security.reset_minutes');
            if ($minutes <= 0 || config('account_security.max_attempts') <= 0) {
                throw new RuntimeException('Nieprawidłowa konfiguracja ważności kodów i limitu prób.');
            }
            $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
            $token = bin2hex(random_bytes(32));
            $email = $purpose === AccountChallenge::VERIFY ? ($current->pending_email ?: $current->email) : $current->email;
            $previous?->delete();
            $challenge = AccountChallenge::create([
                'user_id' => $current->id, 'purpose' => $purpose, 'email' => $email,
                'code_hash' => Hash::make($code), 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes($minutes), 'sent_at' => now(),
            ]);
            $route = $purpose === AccountChallenge::VERIFY ? 'filament.admin.auth.verify-email' : 'filament.admin.auth.reset-password';
            $url = rtrim(config('app.url'), '/').route($route, [], false).'#token='.$token;
            $this->outbox->enqueue($current, [
                'type' => $purpose, 'email' => $email, 'code' => $code, 'url' => $url,
                'minutes' => $minutes, 'locale' => app()->getLocale(),
            ], $challenge);
            Log::info('Utworzono jednorazowe potwierdzenie konta.', ['user_id' => $current->id, 'purpose' => $purpose]);

            return 0;
        });
    }

    public function requestPasswordReset(string $email): void
    {
        $started = microtime(true);
        try {
            $user = User::where('email', AccountRules::email($email))->first();
            if ($user) {
                $this->issue($user, AccountChallenge::RESET);
            }
        } finally {
            $milliseconds = config('account_security.response_ms') + random_int(0, max(0, config('account_security.jitter_ms')));
            $remaining = $milliseconds / 1000 - (microtime(true) - $started);
            if ($remaining > 0) {
                usleep((int) ($remaining * 1000000));
            }
        }
    }

    public function activeToken(string $purpose, #[SensitiveParameter] string $token): ?AccountChallenge
    {
        if (! AccountRules::tokenIsValid($token)) {
            return null;
        }
        $challenge = AccountChallenge::where('purpose', $purpose)->where('token_hash', hash('sha256', strtolower($token)))->first();

        return $challenge?->isActive() ? $challenge : null;
    }

    public function consume(string $purpose, ?User $user = null, #[SensitiveParameter] ?string $code = null, #[SensitiveParameter] ?string $token = null, #[SensitiveParameter] ?string $password = null): array
    {
        $dummy = $code !== null ? Cache::rememberForever('account-security:dummy-code-hash:'.config('hashing.driver'), fn (): string => Hash::make(Str::random(32))) : null;
        if ($token !== null) {
            $user = $this->activeToken($purpose, $token)?->user;
        }
        if (! $user) {
            if ($dummy !== null) {
                Hash::check($code, $dummy);
            }
            return ['result' => 'expired'];
        }

        return DB::transaction(function () use ($purpose, $user, $code, $token, $password, $dummy): array {
            $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $challenge = AccountChallenge::where('user_id', $current->id)->where('purpose', $purpose)->lockForUpdate()->first();
            $codeValid = $code !== null ? Hash::check($code, $challenge?->code_hash ?? $dummy) : false;
            if (! $challenge || $challenge->consumed_at || ! $challenge->expires_at->isFuture()) {
                return ['result' => 'expired'];
            }
            if ($challenge->attempts >= config('account_security.max_attempts')) {
                return ['result' => 'locked'];
            }
            $expectedEmail = $purpose === AccountChallenge::VERIFY ? ($current->pending_email ?: $current->email) : $current->email;
            if ($challenge->email !== $expectedEmail) {
                return ['result' => 'expired'];
            }
            $valid = $token !== null
                ? hash_equals($challenge->token_hash, hash('sha256', strtolower($token)))
                : $codeValid;
            if (! $valid) {
                $challenge->increment('attempts');

                return ['result' => $challenge->attempts >= config('account_security.max_attempts') ? 'locked' : 'invalid'];
            }
            $challenge->update(['consumed_at' => now()]);
            if ($purpose === AccountChallenge::VERIFY) {
                if ($current->pending_email) {
                    if (User::where('email', $current->pending_email)->whereKeyNot($current->id)->exists()) {
                        return ['result' => 'conflict'];
                    }
                    $previousEmail = $current->email;
                    $current->email = $current->pending_email;
                    $current->pending_email = null;
                    $current->auth_version++;
                    $current->remember_token = Str::random(60);
                    $this->notice($current, 'email_changed', $previousEmail);
                    $this->revokeAccess($current);
                }
                $current->email_verified_at = now();
                $current->save();
                event(new Verified($current));
                Log::info('Potwierdzono adres e-mail konta.', ['user_id' => $current->id]);
            } else {
                $current->password = $password;
                $current->auth_version++;
                $current->remember_token = Str::random(60);
                $current->save();
                $this->revokeAccess($current);
                $this->notice($current, 'password_changed', $current->email);
                Log::info('Zresetowano hasło i unieważniono poprzednie sesje konta.', ['user_id' => $current->id]);
            }

            return ['result' => 'success', 'user' => $current];
        });
    }

    public function revokeAccess(User $user): void
    {
        $user->tokens()->delete();
        AccountChallenge::where('user_id', $user->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
        DB::table(config('auth.passwords.'.config('auth.defaults.passwords').'.table'))->where('email', $user->email)->delete();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
        }
    }

    public function requestEmailChange(User $user, string $email): void
    {
        $email = AccountRules::email($email);
        DB::transaction(function () use ($user, $email): void {
            $current = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            validator(['email' => $email], ['email' => AccountRules::unusedEmailRules($current)])->validate();
            AccountChallenge::where('user_id', $current->id)->where('purpose', AccountChallenge::VERIFY)->delete();
            $current->forceFill(['pending_email' => $email])->save();
            $this->issue($current, AccountChallenge::VERIFY);
        });
    }

    public function notice(User $user, string $type, string $email): void
    {
        try {
            $this->outbox->enqueue($user, [
            'type' => $type, 'email' => $email, 'locale' => app()->getLocale(),
            'context' => ['time' => now()->format('Y-m-d H:i:s T'), 'ip' => request()->ip() ?? __('Unknown'), 'browser' => mb_substr(preg_replace('/[\p{Cc}\p{Cf}]/u', '', (string) request()->userAgent()), 0, 160)],
            ]);
        } catch (\Throwable $e) {
            Log::error('Nie udało się przygotować powiadomienia o zmianie zabezpieczeń konta.', ['user_id' => $user->id, 'error_type' => $e::class]);
        }
    }

    public function maskedEmail(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 2).str_repeat('*', max(2, mb_strlen($local) - 2)).'@'.$domain;
    }

    public function readToken(string $key): ?string
    {
        try {
            return session()->has($key) ? Crypt::decryptString(session($key)) : null;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            session()->forget($key);

            return null;
        }
    }

    public function storeToken(string $key, #[SensitiveParameter] string $token): void
    {
        session()->put($key, Crypt::encryptString(strtolower($token)));
    }
}
