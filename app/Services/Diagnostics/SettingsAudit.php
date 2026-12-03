<?php

namespace App\Services\Diagnostics;

use App\Settings\AppSettings;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Events\SavingSettings;
use Spatie\LaravelSettings\Events\SettingsSaved;
use WeakMap;

class SettingsAudit
{
    private WeakMap $before;

    public function __construct()
    {
        $this->before = new WeakMap;
    }

    public function saving(SavingSettings $event): void
    {
        if (config('diagnostics.audit_models') && $event->settings instanceof AppSettings) {
            $this->before[$event->settings] = $event->originalValues?->all() ?? [];
        }
    }

    public function saved(SettingsSaved $event): void
    {
        if (! isset($this->before[$event->settings])) {
            return;
        }
        $before = $this->before[$event->settings];
        unset($this->before[$event->settings]);
        $repository = $event->settings::repository() ?? config('settings.default_repository');
        app(AuditTrail::class)->record('settings.updated', class_basename($event->settings), $event->settings::group(),
            'Ustawienia aplikacji', $before, $event->settings->toArray(), DB::connection(config('settings.repositories.'.$repository.'.connection')));
    }
}
