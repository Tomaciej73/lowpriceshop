<?php

namespace App\Observers;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class ActivityObserver implements ShouldHandleEventsAfterCommit
{
    public function created(Model $model): void { $this->record($model, 'created', 'Utworzono'); }
    public function updated(Model $model): void { $this->record($model, 'updated', 'Zmieniono'); }
    public function deleted(Model $model): void { $this->record($model, 'deleted', 'Usunięto'); }

    private function record(Model $model, string $action, string $message): void
    {
        if (! config('diagnostics.audit_models')) {
            return;
        }
        $actor = auth()->id();
        $entity = match (class_basename($model)) {
            'User' => 'konto', 'Product' => 'produkt', 'Store' => 'sklep', 'ProductSource' => 'źródło produktów', 'Tag' => 'etykietę', 'Url' => 'adres produktu', default => 'rekord',
        };
        Log::info($message.' '.$entity.' #'.$model->getKey().' ('.($actor ? 'użytkownik #'.$actor : (app()->runningInConsole() ? 'system' : 'gość')).').', [
            'event' => 'model.'.$action, 'actor_id' => $actor,
            'entity' => class_basename($model), 'entity_id' => $model->getKey(),
            'changed_fields' => array_values(array_diff(array_keys($model->getChanges()), ['updated_at', 'password', 'remember_token'])),
        ]);
    }
}
