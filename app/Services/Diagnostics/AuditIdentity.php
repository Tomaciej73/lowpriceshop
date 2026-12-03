<?php

namespace App\Services\Diagnostics;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Context;

class AuditIdentity
{
    public function snapshot(?Authenticatable $user, bool $authenticated = true): array
    {
        if ($user === null) {
            return ['type' => app()->runningInConsole() && ! request()->route() ? 'system' : 'guest',
                'id' => null, 'name' => null, 'full_name' => null, 'email' => null, 'phone' => null,
                'role' => null, 'authenticated' => false, 'identity_source' => 'event'];
        }
        $attributes = $user instanceof User ? $user->getAttributes() : [];
        return ['type' => 'user', 'id' => $user->getAuthIdentifier(), 'name' => $attributes['name'] ?? null,
            'full_name' => $attributes['full_name'] ?? null, 'email' => $attributes['email'] ?? null,
            'phone' => $attributes['phone'] ?? null, 'role' => $user instanceof User ? $user->role?->value : null,
            'authenticated' => $authenticated, 'identity_source' => 'event'];
    }

    public function current(): array
    {
        if (Context::hasHidden('audit.queue')) {
            $initiator = Context::getHidden('audit.queue')['initiator'] ?? null;
            if (is_array($initiator) && in_array($initiator['type'] ?? null, ['user', 'guest', 'system'], true)) {
                return [...$initiator, 'authenticated' => false, 'identity_source' => 'queued_initiator'];
            }
            return [...$this->snapshot(null, false), 'type' => 'unknown', 'identity_source' => 'unavailable'];
        }
        return $this->snapshot(auth()->user());
    }

    public function storedProfile(int|string|null $id): ?array
    {
        if ($id === null || ! ctype_digit((string) $id)) {
            return null;
        }
        $user = User::find($id);
        return $user ? $this->snapshot($user, false) : null;
    }

    public function label(array $identity): string
    {
        return filled($identity['full_name'] ?? null) ? $identity['full_name']
            : ($identity['name'] ?? match ($identity['type'] ?? null) {
                'system' => 'System', 'guest' => 'Gość', default => 'Nie zapisano tożsamości',
            });
    }
}
