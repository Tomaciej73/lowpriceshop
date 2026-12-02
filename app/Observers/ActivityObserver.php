<?php

namespace App\Observers;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ActivityObserver implements ShouldHandleEventsAfterCommit
{
    public function created(Model $model): void { $this->record($model, 'created', 'Utworzono rekord aplikacji.'); }
    public function updated(Model $model): void { $this->record($model, 'updated', 'Zmieniono rekord aplikacji.'); }
    public function deleted(Model $model): void { $this->record($model, 'deleted', 'Usunięto rekord aplikacji.'); }

    private function record(Model $model, string $action, string $message): void
    {
        if (! config('diagnostics.audit_models')) {
            return;
        }
        Log::info($message, [
            'event' => 'model.'.$action, 'actor_id' => auth()->id(),
            'entity' => class_basename($model), 'entity_id' => $model->getKey(),
            'changed_fields' => array_values(array_diff(array_keys($model->getChanges()), ['updated_at', 'password', 'remember_token'])),
        ]);
    }
}
