<?php

namespace App\Services\Accounts;

use App\Jobs\DeliverAccountMail;
use App\Mail\AccountSecurityMail;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use Illuminate\Support\Testing\Fakes\MailFake;

class AccountMailOutbox
{
    public function ensureMailAvailable(): void
    {
        if (! (Mail::getFacadeRoot() instanceof MailFake) && ! $this->isDeliverableTransport(config('mail.default'))) {
            throw new RuntimeException('Wysyłka wiadomości uwierzytelniających wymaga skonfigurowanej poczty.');
        }
    }

    private function isDeliverableTransport(string $name, array $visited = []): bool
    {
        if (in_array($name, $visited, true)) {
            return false;
        }
        $config = config('mail.mailers.'.$name, []);
        if (in_array($config['transport'] ?? null, ['failover', 'roundrobin'], true)) {
            return ! empty($config['mailers']) && collect($config['mailers'])->every(fn (string $child): bool => $this->isDeliverableTransport($child, [...$visited, $name]));
        }

        return in_array($config['transport'] ?? null, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun', 'sendmail'], true);
    }

    public function enqueue(User $user, #[SensitiveParameter] array $payload, ?AccountChallenge $challenge = null): void
    {
        $this->ensureMailAvailable();
        $delivery = AccountMailDelivery::create([
            'user_id' => $user->id,
            'account_challenge_id' => $challenge?->id,
            'payload' => $payload,
            'available_at' => now(),
        ]);
        // The database row is the durable outbox. The minute scheduler recovers
        // delivery even when publishing to the queue is temporarily unavailable.
        $publish = function () use ($delivery): void {
            try {
                DeliverAccountMail::dispatch($delivery->id);
            } catch (Throwable $e) {
                Log::warning('Wiadomość uwierzytelniająca oczekuje w skrzynce nadawczej.', ['delivery_id' => $delivery->id, 'error_type' => $e::class]);
            }
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($publish);
        } else {
            $publish();
        }
    }

    private function eligible($query): void
    {
        $query->where(fn ($ready) => $ready->whereIn('status', ['pending', 'retry'])->where('available_at', '<=', now()))
            ->orWhere(fn ($stale) => $stale->where('status', 'processing')->where('locked_at', '<=', now()->subSeconds(config('account_security.outbox.lock_seconds'))));
    }

    public function processPending(): int
    {
        $ids = AccountMailDelivery::query()->where(fn ($query) => $this->eligible($query))
            ->orderBy('available_at')->limit(config('account_security.outbox.batch'))->pluck('id');
        $sent = 0;
        foreach ($ids as $id) {
            $sent += (int) $this->deliver($id);
        }
        AccountChallenge::where('expires_at', '<=', now())->delete();
        AccountMailDelivery::whereIn('status', ['sent', 'cancelled', 'failed'])
            ->where('created_at', '<', now()->subDays(config('account_security.outbox.retention_days')))->delete();

        return $sent;
    }

    public function deliver(int $id): bool
    {
        $lock = (string) Str::uuid();
        $claimed = AccountMailDelivery::whereKey($id)->where(fn ($query) => $this->eligible($query))
            ->update(['status' => 'processing', 'lock_token' => $lock, 'locked_at' => now()]);
        if ($claimed !== 1) {
            return false;
        }
        $delivery = AccountMailDelivery::whereKey($id)->where('lock_token', $lock)->firstOrFail();
        $delivery->increment('attempts');
        try {
            $this->ensureMailAvailable();
            if ($delivery->account_challenge_id !== null) {
                $challenge = $delivery->challenge;
                if (! $challenge?->isActive() || ! $this->stillMatches($challenge)) {
                    $delivery->update(['status' => 'cancelled', 'payload' => null, 'lock_token' => null, 'locked_at' => null]);

                    return false;
                }
            }
            Mail::send(new AccountSecurityMail($delivery->payload));
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'payload' => null, 'lock_token' => null, 'locked_at' => null]);
            Log::info('Dostarczono wiadomość dotyczącą bezpieczeństwa konta.', ['delivery_id' => $delivery->id, 'user_id' => $delivery->user_id]);

            return true;
        } catch (Throwable $e) {
            $delay = min(config('account_security.outbox.retry_max_seconds'), config('account_security.outbox.retry_seconds') * 2 ** max(0, $delivery->attempts - 1));
            $failed = $delivery->attempts >= config('account_security.outbox.attempts');
            $delivery->update([
                'status' => $failed ? 'failed' : 'retry',
                'available_at' => now()->addSeconds($delay),
                'lock_token' => null, 'locked_at' => null,
                ...($failed ? ['payload' => null] : []),
            ]);
            // SMTP exception text can include transport debug data. Never log
            // message bodies, codes, URLs, credentials or plaintext addresses.
            Log::error('Nie udało się dostarczyć wiadomości dotyczącej konta.', ['delivery_id' => $id, 'error_type' => $e::class]);

            return false;
        }
    }

    private function stillMatches(AccountChallenge $challenge): bool
    {
        $user = $challenge->user;

        return $user !== null && $challenge->email === ($challenge->purpose === AccountChallenge::VERIFY ? ($user->pending_email ?: $user->email) : $user->email);
    }
}
