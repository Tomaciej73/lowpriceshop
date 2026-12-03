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
        Event::listen(Login::class, [AuthenticationAudit::class, 'login']);
        Event::listen(Logout::class, [AuthenticationAudit::class, 'logout']);
        Event::listen(Failed::class, [AuthenticationAudit::class, 'failed']);
        \Illuminate\Queue\Queue::createPayloadUsing(fn () => app(QueueAudit::class)->capture());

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
        Queue::before(fn ($event) => app(QueueAudit::class)->started($event));
        Queue::after(fn ($event) => app(QueueAudit::class)->finished($event));
        Queue::failing(fn ($event) => app(QueueAudit::class)->failed($event));
        Queue::exceptionOccurred(fn ($event) => app(QueueAudit::class)->exception($event));
    }
}
