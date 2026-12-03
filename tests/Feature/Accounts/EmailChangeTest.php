<?php

namespace Tests\Feature\Accounts;

use App\Filament\Pages\Auth\VerifyEmail;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\User;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Accounts\AccountSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Queue::fake();
    }

    public function test_incorrect_current_password_cannot_change_email_or_enqueue_messages(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['email' => 'new@example.test', 'current_password' => 'incorrect'])
            ->call('save')->assertHasFormErrors(['current_password']);
        $this->assertNull($user->fresh()->pending_email);
        $this->assertDatabaseCount('account_mail_deliveries', 0);
    }

    public function test_registered_and_pending_addresses_are_reserved_including_legacy_case_and_spaces(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        DB::table('users')->where('id', $other->id)->update(['email' => ' TAKEN@EXAMPLE.TEST ', 'pending_email' => ' RESERVED@EXAMPLE.TEST ']);
        $this->actingAs($user);
        foreach (['taken@example.test', 'reserved@example.test'] as $email) {
            Livewire::test(EditUser::class, ['record' => $user->id])
                ->fillForm(['email' => $email, 'current_password' => 'password'])
                ->call('save')->assertHasFormErrors(['email']);
        }
        $this->assertNull($user->fresh()->pending_email);
        $this->assertDatabaseCount('account_mail_deliveries', 0);
    }

    public function test_same_pending_address_reopens_confirmation_without_resetting_code_or_limits(): void
    {
        $user = User::factory()->create();
        $security = app(AccountSecurity::class);
        $security->requestEmailChange($user, 'new@example.test');
        $challenge = AccountChallenge::sole();
        $challenge->update(['attempts' => 2]);
        $this->actingAs($user->fresh());
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['email' => ' NEW@EXAMPLE.TEST ', 'current_password' => 'password'])
            ->call('save')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->assertSame($challenge->id, AccountChallenge::sole()->id);
        $this->assertSame($challenge->code_hash, AccountChallenge::sole()->code_hash);
        $this->assertSame(2, AccountChallenge::sole()->attempts);
        $this->assertDatabaseCount('account_mail_deliveries', 2);
        Livewire::test(VerifyEmail::class)->assertSet('isEmailChange', true);
    }

    public function test_pending_confirmation_can_be_resumed_without_requesting_another_message(): void
    {
        $user = User::factory()->create();
        app(AccountSecurity::class)->requestEmailChange($user, 'new@example.test');
        $this->actingAs($user->fresh());
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->assertSee('new@example.test')->call('resumeEmailConfirmation')
            ->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->assertDatabaseCount('account_mail_deliveries', 2);
    }

    public function test_mail_preparation_failure_rolls_back_profile_password_and_pending_address(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $original = $user->fresh()->only(['email', 'password', 'auth_version']);
        $this->actingAs($user);
        $outbox = $this->mock(AccountMailOutbox::class);
        $outbox->shouldReceive('ensureMailAvailable')->once()->andThrow(new \RuntimeException('Test transport unavailable'));
        $outbox->shouldReceive('enqueue')->andReturnNull();
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['name' => 'After', 'email' => 'new@example.test', 'password' => 'Changed-password-2026!', 'current_password' => 'password'])
            ->call('save')->assertHasFormErrors(['email']);
        $fresh = $user->fresh();
        $this->assertSame('Before', $fresh->name);
        $this->assertSame($original, $fresh->only(['email', 'password', 'auth_version']));
        $this->assertNull($fresh->pending_email);
        $this->assertDatabaseCount('account_challenges', 0);
        $this->assertDatabaseCount('account_mail_deliveries', 0);
    }

    public function test_replacing_pending_address_invalidates_the_previous_code_and_queued_message(): void
    {
        $user = User::factory()->create();
        $security = app(AccountSecurity::class);
        $security->requestEmailChange($user, 'first@example.test');
        $first = AccountMailDelivery::whereNotNull('account_challenge_id')->sole();
        $payload = $first->payload;
        $security->requestEmailChange($user, 'second@example.test');
        $this->assertSame('expired', $security->consume(AccountChallenge::VERIFY, token: substr($payload['url'], strpos($payload['url'], '#token=') + 7))['result']);
        $this->assertFalse(app(AccountMailOutbox::class)->deliver($first->id));
        $this->assertDatabaseMissing('account_mail_deliveries', ['id' => $first->id]);
        Mail::assertNothingSent();
        $this->assertSame('second@example.test', $user->fresh()->pending_email);
    }

    public function test_confirmation_revokes_existing_sessions_tokens_and_old_address_reset_links(): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        $user->createToken('test');
        $table = config('auth.passwords.'.config('auth.defaults.passwords').'.table');
        DB::table($table)->insert(['email' => $oldEmail, 'token' => 'old-password-broker-token', 'created_at' => now()]);
        config(['session.driver' => 'database']);
        DB::table(config('session.table'))->insert(['id' => 'old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $security = app(AccountSecurity::class);
        $security->requestEmailChange($user, 'new@example.test');
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $result = $security->consume(AccountChallenge::VERIFY, $user, $payload['code']);
        $this->assertSame('success', $result['result']);
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertSame((int) $user->auth_version + 1, $user->fresh()->auth_version);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseMissing(config('session.table'), ['id' => 'old-session']);
        $this->assertDatabaseMissing($table, ['email' => $oldEmail]);
        $this->assertSame('expired', $security->consume(AccountChallenge::VERIFY, $user->fresh(), $payload['code'])['result']);
    }
}
