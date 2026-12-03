<?php

namespace App\Services\Diagnostics;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use App\Models\ProductTag;

class AuditTrail
{
    public function model(Model $model, string $action): void
    {
        if (! config('diagnostics.audit_models')) {
            return;
        }
        $original = $model->getRawOriginal();
        $current = $model->getAttributes();
        if ($action === 'updated') {
            // Eloquent may normalize unchanged form values (for example 1 and
            // "1"). Audit only attributes actually written by this save.
            $written = $model->getChanges();
            $original = array_intersect_key($original, $written);
            $current = array_intersect_key($current, $written);
        }
        $before = $action === 'created' ? null : $this->attributes($model, $original);
        $after = $action === 'deleted' ? null : $this->attributes($model, $current);
        $id = $model instanceof ProductTag ? $model->taggable_id.':'.$model->tag_id : $model->getKey();
        $label = $model instanceof ProductTag ? 'produkt #'.$model->taggable_id.' / etykieta #'.$model->tag_id
            : (string) ($model->getAttribute('name') ?? $model->getAttribute('title') ?? $model->getKey());
        $this->record('model.'.$action, class_basename($model), $id, $label,
            $before, $after, $model->getConnection());
    }

    public function record(string $event, string $entity, int|string|null $id, string $label, ?array $before, ?array $after, Connection $connection): void
    {
        if (! config('diagnostics.audit_models')) {
            return;
        }
        $changes = $this->diff($before ?? [], $after ?? []);
        if ($changes === []) {
            return;
        }
        // Capture the actor and values now, before another save, logout or commit
        // can change the model instance or the authenticated user.
        $user = auth()->user();
        $actor = $user ? ['type' => 'user', 'id' => $user->getAuthIdentifier(), 'name' => $user->name, 'role' => $user->role?->value]
            : ['type' => app()->runningInConsole() && ! request()->route() ? 'system' : 'guest', 'id' => null, 'name' => null];
        $operation = match ($event) {
            'model.created' => 'create', 'model.deleted' => 'delete', default => 'update',
        };
        $details = new AuditDetails([
            'operation' => $operation, 'occurred_at' => now()->toIso8601String(),
            'actor' => $actor, 'entity' => ['type' => $entity, 'id' => $id, 'name' => $label],
            'source' => ['route' => request()->route()?->getName(), 'ip' => request()->route() ? request()->ip() : null,
                'access_id' => $user?->currentAccessToken() instanceof PersonalAccessToken ? $user->currentAccessToken()->getKey() : null],
            'before' => $before, 'after' => $after, 'changes' => $changes,
        ]);
        $entityName = match ($entity) {
            'User' => 'konto', 'Product' => 'produkt', 'Store' => 'sklep', 'ProductSource' => 'źródło produktów',
            'Tag' => 'etykietę', 'Url' => 'adres produktu', 'ProductTag' => 'powiązanie etykiety',
            'PersonalAccessToken' => 'klucz API', 'AppSettings' => 'ustawienia aplikacji', default => 'rekord',
        };
        $verb = match ($operation) { 'create' => 'Utworzono', 'delete' => 'Usunięto', default => 'Zmieniono' };
        $who = $user ? $user->name.' (#'.$user->getAuthIdentifier().')' : ($actor['type'] === 'system' ? 'system' : 'gość');
        $message = $verb.' '.$entityName.' „'.$label.'”'.($id !== null ? ' (#'.$id.')' : '').'. Wykonawca: '.$who.'.';
        $context = ['event' => $event, 'actor_id' => $actor['id'], 'entity' => $entity, 'entity_id' => $id,
            'changed_fields' => array_keys($changes), 'request_id' => Context::get('request_id'), 'audit' => $details];
        $write = static fn () => Log::info($message, $context);
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($write);
        } else {
            $write();
        }
    }

    private function attributes(Model $model, array $attributes): array
    {
        $attributes = array_diff_key($attributes, array_flip(config('diagnostics.audit_ignored_fields', [])));
        foreach ($attributes as $field => &$value) {
            if (is_string($value) && in_array(substr(ltrim($value), 0, 1), ['[', '{'], true)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
            if ($value !== null && $model->hasCast($field, ['bool', 'boolean'])) {
                $value = (bool) $value;
            }
        }
        return $attributes;
    }

    private function diff(array $before, array $after, string $prefix = ''): array
    {
        $changes = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $hasBefore = array_key_exists($field, $before);
            $hasAfter = array_key_exists($field, $after);
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($hasBefore === $hasAfter && $old === $new) {
                continue;
            }
            $path = $prefix.(string) $field;
            if (is_array($old) && is_array($new) && ($old === [] || ! array_is_list($old)) && ($new === [] || ! array_is_list($new))) {
                $changes += $this->diff($old, $new, $path.'.');
            } else {
                $changes[$path] = ['before' => $old, 'after' => $new,
                    'change' => ! $hasBefore ? 'added' : (! $hasAfter ? 'removed' : 'changed')];
            }
        }
        return $changes;
    }
}
