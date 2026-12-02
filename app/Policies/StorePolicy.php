<?php

namespace App\Policies;

use App\Models\Store;
use App\Models\User;

/**
 * Shared scraping rules and credentials are managed by administrators.
 * Product URL imports can still create deterministic store rules internally.
 */
class StorePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, Store $store): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Store $store): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, Store $store): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
