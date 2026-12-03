<?php

namespace App\Observers;

use App\Services\Diagnostics\AuditTrail;
use Illuminate\Database\Eloquent\Model;

class ActivityObserver
{
    public function created(Model $model): void { app(AuditTrail::class)->model($model, 'created'); }
    public function updated(Model $model): void { app(AuditTrail::class)->model($model, 'updated'); }
    public function deleted(Model $model): void { app(AuditTrail::class)->model($model, 'deleted'); }
}
