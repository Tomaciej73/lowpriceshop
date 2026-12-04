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
use App\Services\Mail\MailConfigurationException;
use App\Services\Mail\MailDeliveryFailure;
use Illuminate\Support\Facades\Context;

class AccountMailOutbox
{
    public function ensureMailAvailable(): void
    {
        if (Mail::getFacadeRoot() instanceof MailFake) {
            return;
        }
        if (! $this->isDeliverableTransport(config('mail.default'))) {
            throw new MailConfigurationException('mail_disabled');
        }
        if (config('mail.default') === 'smtp' && blank(config('mail.mailers.smtp.host'))) {
            throw new MailConfigurationException('smtp_host_missing');
        }
        if (config('mail.default') === 'smtp') {
            \App\Services\Mail\SmtpTransportFactory::assertCredentialsComplete(app(\App\Services\Mail\SmtpTransportFactory::class)->configuration());
        }
        if (blank(config('mail.from.address'))) {
            throw new MailConfigurationException('mail_sender_missing');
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
            'request_id' => Context::get('request_id'),
        ]);
        Log::info('Wiadomość #'.$delivery->id.' dla konta #'.$user->id.' oczekuje na wysłanie.', ['event' => 'mail.queued', 'delivery_id' => $delivery->id, 'request_id' => $delivery->request_id, 'user_id' => $user->id, 'message_type' => $payload['type']]);
        // The database row is the durable outbox. The minute scheduler recovers
        // delivery even when publishing to the queue is temporarily unavailable.
        $publish = function () use ($delivery): void {
            try {
                DeliverAccountMail::dispatch($delivery->id);
                Log::debug('Przekazano wysyłkę #'.$delivery->id.' do procesu kolejki.', ['event' => 'mail.dispatched', 'delivery_id' => $delivery->id, 'request_id' => $delivery->request_id]);
            } catch (Throwable $e) {
                Log::warning('Publikacja zadania nie powiodła się. Harmonogram ponowi wysyłkę ze skrzynki nadawczej.', ['event' => 'mail.dispatch_failed', 'delivery_id' => $delivery->id, 'request_id' => $delivery->request_id, 'error_type' => $e::class]);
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
            Log::debug('Pominięto zlecenie wysyłki: nie jest gotowe lub obsługuje je inny proces.', ['event' => 'mail.skipped', 'delivery_id' => $id]);
            return false;
        }
        $delivery = AccountMailDelivery::whereKey($id)->where('lock_token', $lock)->firstOrFail();
        $delivery->increment('attempts');
        $context = ['delivery_id' => $id, 'request_id' => $delivery->request_id, 'user_id' => $delivery->user_id, 'attempt' => $delivery->attempts, 'mailer' => config('mail.default')];
        try {
            $this->ensureMailAvailable();
            if ($delivery->account_challenge_id !== null) {
                $challenge = $delivery->challenge;
                if (! $challenge?->isActive() || ! $this->stillMatches($challenge)) {
                    $delivery->update(['status' => 'cancelled', 'payload' => null, 'lock_token' => null, 'locked_at' => null]);
                    Log::notice('Anulowano wysyłkę: kod wygasł, został użyty lub zmieniono adres odbiorcy.', ['event' => 'mail.cancelled', ...$context]);

                    return false;
                }
            }
            Log::info('Rozpoczęto wysyłkę wiadomości #'.$id.'. Próba '.$delivery->attempts.'.', ['event' => 'mail.sending', ...$context]);
            $smtp = app(\App\Services\Mail\SmtpTransportFactory::class)->configuration();
            Log::debug('Wysyłka #'.$id.': połączenie z '.($smtp['host'] ?? 'nieustawionym serwerem').':'.($smtp['port'] ?? '?').', tryb '.($smtp['scheme'] ?? 'smtp').', nazwa certyfikatu '.(($smtp['peer_name'] ?? null) ?: ($smtp['host'] ?? '?')).'.', ['event' => 'mail.transport', ...$context]);
            $sent = Mail::send(new AccountSecurityMail($delivery->payload));
            if ($sent === null && ! (Mail::getFacadeRoot() instanceof MailFake)) {
                throw new RuntimeException('Transport pocztowy nie potwierdził wysyłki wiadomości.');
            }
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'payload' => null, 'lock_token' => null, 'locked_at' => null, 'last_error_code' => null, 'last_error_reason' => null]);
            Log::info('Wiadomość #'.$id.' została przyjęta przez SMTP do doręczenia.', ['event' => 'mail.accepted', ...$context]);

            return true;
        } catch (Throwable $e) {
            $failure = MailDeliveryFailure::describe($e);
            $delay = min(config('account_security.outbox.retry_max_seconds'), config('account_security.outbox.retry_seconds') * 2 ** max(0, $delivery->attempts - 1));
            $failed = $delivery->attempts >= config('account_security.outbox.attempts');
            $delivery->update([
                'status' => $failed ? 'failed' : 'retry',
                'available_at' => now()->addSeconds($delay),
                'lock_token' => null, 'locked_at' => null,
                'last_error_code' => $failure['error_code'], 'last_error_reason' => $failure['reason'],
                ...($failed ? ['payload' => null] : []),
            ]);
            // SMTP exception text can include transport debug data. Never log
            // message bodies, codes, URLs, credentials or plaintext addresses.
            Log::debug('Szczegóły błędu wysyłki #'.$id.': '.$failure['details'], ['event' => 'mail.failure_details', ...$context, ...$failure]);
            Log::log($failed ? 'error' : 'warning', 'Wysyłka #'.$id.': '.$failure['reason'].' '.($failed ? 'Wyczerpano limit prób.' : 'Ponowienie za '.$delay.' s.'), ['event' => $failed ? 'mail.failed' : 'mail.retry', ...$context, ...$failure, 'retry_in_seconds' => $failed ? null : $delay]);

            return false;
        }
    }

    private function stillMatches(AccountChallenge $challenge): bool
    {
        $user = $challenge->user;

        return $user !== null && $challenge->email === ($challenge->purpose === AccountChallenge::VERIFY ? ($user->pending_email ?: $user->email) : $user->email);
    }
}
