<?php

namespace Tests\Feature\Accounts;

use App\Filament\Pages\Auth\VerifyEmail;
use App\Filament\Pages\Login;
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
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function confirmationModes(): array
    {
        return [['code'], ['link']];
    }

    #[DataProvider('confirmationModes')]
    public function test_combined_password_and_email_change_keeps_the_confirmation_step_accessible(string $mode): void
    {
        $user = User::factory()->create();
        $password = 'Changed-password-2026!';
        $this->actingAs($user);

        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['email' => 'new@example.test', 'password' => $password,
                'passwordConfirmation' => $password, 'current_password' => 'password'])
            ->call('save')->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.verify-email'));

        $this->assertGuest();
        $this->assertSame($user->id, app(AccountSecurity::class)->pendingUser()?->id);
        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $this->get(route('filament.admin.auth.verify-email'))->assertOk()->assertSee(__('Confirmation code'));
        $confirmation = Livewire::test(VerifyEmail::class);
        if ($mode === 'link') {
            $confirmation->call('prepareLink', $this->token($payload))->assertSet('linkReady', true);
        }
        $confirmation->fillForm(['code' => $payload['code']])->call('verify')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.pages.home-dashboard'));
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame('new@example.test', $user->fresh()->email);
    }

    private function token(array $payload): string
    {
        return substr($payload['url'], strpos($payload['url'], '#token=') + 7);
    }

    private function signOut(): void
    {
        auth()->logout();
        session()->invalidate();
        session()->regenerateToken();
    }

    public function test_an_autofilled_new_password_cannot_silently_change_login_details(): void
    {
        $user = User::factory()->create();
        $original = $user->fresh()->only(['email', 'password', 'auth_version']);
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['email' => 'new@example.test', 'password' => 'Autofilled-password-2026!', 'current_password' => 'password'])
            ->call('save')->assertHasFormErrors(['passwordConfirmation']);
        $this->assertSame($original, $user->fresh()->only(['email', 'password', 'auth_version']));
        $this->assertNull($user->fresh()->pending_email);
        $this->assertDatabaseCount('account_mail_deliveries', 0);
        $this->assertAuthenticatedAs($user);
    }

    public function test_email_only_change_preserves_password_and_old_login_until_confirmation_then_new_login_works(): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        $hash = $user->password;
        $version = $user->fresh()->auth_version;
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->assertFormSet(['password' => null, 'passwordConfirmation' => null])
            ->fillForm(['email' => 'new@example.test', 'current_password' => 'password'])
            ->call('save')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame($version, $user->fresh()->auth_version);
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $this->signOut();

        Livewire::test(Login::class)->fillForm(['email' => 'new@example.test', 'password' => 'password'])
            ->call('authenticate')->assertHasFormErrors(['email']);
        Livewire::test(Login::class)->fillForm(['email' => $oldEmail, 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $payload['code']])->call('verify')->assertHasNoFormErrors();
        $this->assertSame($hash, $user->fresh()->password);
        $this->signOut();
        Livewire::test(Login::class)->fillForm(['email' => $oldEmail, 'password' => 'password'])
            ->call('authenticate')->assertHasFormErrors(['email']);
        Livewire::test(Login::class)->fillForm(['email' => 'new@example.test', 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user->fresh());
        $this->get(route('filament.admin.pages.home-dashboard'))->assertOk();
    }

    public function test_change_link_in_a_new_browser_asks_for_current_password_and_is_single_use(): void
    {
        $user = User::factory()->create();
        app(AccountSecurity::class)->requestEmailChange($user, 'new@example.test');
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $token = $this->token($payload);
        $confirmation = Livewire::test(VerifyEmail::class)->call('prepareLink', $token)
            ->assertSet('isEmailChange', true)->assertSee(__('Current password'))
            ->assertDontSee(__('Sign in with the email address and password used at registration to continue activation.'));
        $this->assertNull(app(AccountSecurity::class)->pendingUser());
        $confirmation->fillForm(['password' => 'incorrect'])->call('verify')->assertHasFormErrors(['password']);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertGuest();
        $confirmation->fillForm(['password' => 'password'])->call('verify')->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.pages.home-dashboard'));
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->signOut();
        Livewire::test(VerifyEmail::class)->call('prepareLink', $token)->assertHasFormErrors(['code']);
        $this->assertGuest();
    }

    public function test_link_password_confirmation_has_a_configurable_attempt_limit(): void
    {
        config(['account_security.limits.login' => 2]);
        $user = User::factory()->create();
        app(AccountSecurity::class)->requestEmailChange($user, 'new@example.test');
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $confirmation = Livewire::test(VerifyEmail::class)->call('prepareLink', $this->token($payload));
        for ($i = 0; $i < 2; $i++) {
            $confirmation->fillForm(['password' => 'incorrect'])->call('verify')->assertHasFormErrors(['password']);
        }
        $confirmation->fillForm(['password' => 'password'])->call('verify')->assertHasFormErrors(['password']);
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertGuest();
    }

    public function test_another_signed_in_account_cannot_consume_the_email_change_link(): void
    {
        $user = User::factory()->create();
        app(AccountSecurity::class)->requestEmailChange($user, 'new@example.test');
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $other = User::factory()->create();
        $this->actingAs($other);
        Livewire::test(VerifyEmail::class)->call('prepareLink', $this->token($payload))
            ->assertHasFormErrors(['code'])->assertSet('linkReady', false);
        $this->assertAuthenticatedAs($other);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public function test_expired_email_change_link_leaves_old_login_working_and_allows_a_new_code(): void
    {
        $user = User::factory()->create();
        app(AccountSecurity::class)->requestEmailChange($user, 'new@example.test');
        $payload = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $this->travel(config('account_security.verification_minutes') + 1)->minutes();
        Livewire::test(VerifyEmail::class)->call('prepareLink', $this->token($payload))->assertHasFormErrors(['code']);
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        Livewire::test(VerifyEmail::class)->call('resend')->assertHasNoFormErrors()->assertSet('linkReady', false);
        $new = AccountMailDelivery::whereNotNull('account_challenge_id')->latest('id')->first()->payload;
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $new['code']])->call('verify')->assertHasNoFormErrors();
        $this->assertSame('new@example.test', $user->fresh()->email);
    }

    public function test_a_lost_confirmation_session_can_be_recovered_by_resetting_password_at_the_old_address(): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['email' => 'new@example.test', 'password' => 'Changed-password-2026!',
                'passwordConfirmation' => 'Changed-password-2026!', 'current_password' => 'password'])
            ->call('save')->assertHasNoFormErrors();
        $old = AccountMailDelivery::whereNotNull('account_challenge_id')->sole()->payload;
        $this->signOut();
        $security = app(AccountSecurity::class);
        $security->requestPasswordReset($oldEmail);
        $reset = AccountMailDelivery::whereNotNull('account_challenge_id')->latest('id')->first()->payload;
        $password = 'Recovered-password-2026!';
        $this->assertSame('success', $security->consume(AccountChallenge::RESET, token: $this->token($reset), password: $password)['result']);
        $this->assertSame($oldEmail, $user->fresh()->email);
        $this->assertNull($security->activeToken(AccountChallenge::VERIFY, $this->token($old)));
        Livewire::test(Login::class)->fillForm(['email' => $oldEmail, 'password' => $password])->call('authenticate')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->travel(config('account_security.resend_seconds') + 1)->seconds();
        Livewire::test(VerifyEmail::class)->call('resend')->assertHasNoFormErrors();
        $new = AccountMailDelivery::whereNotNull('account_challenge_id')->latest('id')->first()->payload;
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $new['code']])->call('verify')->assertHasNoFormErrors();
        $this->signOut();
        Livewire::test(Login::class)->fillForm(['email' => 'new@example.test', 'password' => $password])->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user->fresh());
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
            ->fillForm(['name' => 'After', 'email' => 'new@example.test', 'password' => 'Changed-password-2026!', 'passwordConfirmation' => 'Changed-password-2026!', 'current_password' => 'password'])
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
