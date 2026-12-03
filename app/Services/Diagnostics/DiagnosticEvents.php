<?php

namespace App\Services\Diagnostics;

use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductTag;
use App\Models\Store;
use App\Models\Tag;
use App\Models\Url;
use App\Models\User;
use App\Observers\ActivityObserver;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class DiagnosticEvents
{
    public static function register(): void
    {
        foreach ([User::class, Product::class, Store::class, ProductSource::class, Tag::class, Url::class, ProductTag::class, \Laravel\Sanctum\PersonalAccessToken::class] as $model) {
            $model::observe(ActivityObserver::class);
        }
        $settingsAudit = new SettingsAudit;
        Event::listen(\Spatie\LaravelSettings\Events\SavingSettings::class, [$settingsAudit, 'saving']);
        Event::listen(\Spatie\LaravelSettings\Events\SettingsSaved::class, [$settingsAudit, 'saved']);
        Event::listen(Login::class, fn (Login $event) => Log::info('Użytkownik #'.$event->user->getAuthIdentifier().' zalogował się do aplikacji.', ['event' => 'auth.login', 'actor_id' => $event->user->getAuthIdentifier(), 'guard' => $event->guard]));
        Event::listen(Logout::class, fn (Logout $event) => Log::info('Zakończono sesję'.($event->user ? ' użytkownika #'.$event->user->getAuthIdentifier() : '').'.', ['event' => 'auth.logout', 'actor_id' => $event->user?->getAuthIdentifier(), 'guard' => $event->guard]));
        Event::listen(Failed::class, fn (Failed $event) => Log::warning('Odrzucono próbę logowania'.($event->user ? ' do konta #'.$event->user->getAuthIdentifier() : ': nieprawidłowe dane konta').'.', ['event' => 'auth.failed', 'actor_id' => $event->user?->getAuthIdentifier(), 'guard' => $event->guard]));

        $nextHeartbeat = 0;
        Queue::looping(function () use (&$nextHeartbeat): void {
            if (time() >= $nextHeartbeat) {
                if ($nextHeartbeat === 0) {
                    Log::info('Uruchomiono proces obsługi kolejki.', ['event' => 'queue.worker_started', 'worker_pid' => getmypid(), 'connection' => config('queue.default')]);
                }
                Cache::forever('diagnostics:queue:last_loop', now()->toIso8601String());
                if (config('diagnostics.queue_heartbeat_logs')) {
                    Log::debug('Proces kolejki oczekuje na kolejne zadania.', ['event' => 'queue.heartbeat', 'worker_pid' => getmypid(), 'connection' => config('queue.default')]);
                }
                $nextHeartbeat = time() + max(1, config('diagnostics.heartbeat_seconds'));
            }
        });
        Queue::before(fn ($event) => Log::debug('Rozpoczęto zadanie kolejki.', ['event' => 'queue.started', 'job_type' => $event->job->resolveName(), 'job_id' => $event->job->getJobId()]));
        Queue::after(fn ($event) => Log::debug('Zakończono zadanie kolejki.', ['event' => 'queue.finished', 'job_type' => $event->job->resolveName(), 'job_id' => $event->job->getJobId()]));
        Queue::failing(fn ($event) => Log::error('Zadanie kolejki zakończyło się błędem.', ['event' => 'queue.failed', 'job_type' => $event->job->resolveName(), 'job_id' => $event->job->getJobId(), 'error_type' => $event->exception::class, 'reason' => app(\App\Logging\RedactSensitiveData::class)->text($event->exception->getMessage())]));
    }
}
