<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\StoreResource\Pages\EditStore;
use App\Filament\Resources\StoreResource\Pages\ListStores;
use App\Models\Store;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Shared store configuration is restricted to administrators in the public app.
 */
class StorePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_users_cannot_access_shared_store_configuration(): void
    {
        $user = User::factory()->create();
        $store = Store::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->assertFalse($user->can('viewAny', Store::class));
        $this->assertFalse($user->can('view', $store));
        $this->assertFalse($user->can('create', Store::class));
        $this->assertFalse($user->can('update', $store));
    }

    public function test_only_an_admin_can_delete_a_store(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create(['user_id' => $user->id]);

        $this->assertFalse($user->can('delete', $store));
        $this->assertFalse($user->can('deleteAny', Store::class));
        $this->assertTrue($admin->can('delete', $store));
        $this->assertTrue($admin->can('deleteAny', Store::class));
    }

    public function test_edit_page_rejects_a_non_admin(): void
    {
        $this->actingAs(User::factory()->create());
        $store = Store::factory()->create();

        Livewire::test(EditStore::class, ['record' => $store->getKey()])
            ->assertForbidden();
    }

    public function test_edit_page_shows_delete_to_an_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $store = Store::factory()->create();

        Livewire::test(EditStore::class, ['record' => $store->getKey()])
            ->assertActionVisible(DeleteAction::class);
    }

    public function test_list_page_rejects_a_non_admin(): void
    {
        $this->actingAs(User::factory()->create());
        Store::factory()->create();

        Livewire::test(ListStores::class)
            ->assertForbidden();
    }
}
