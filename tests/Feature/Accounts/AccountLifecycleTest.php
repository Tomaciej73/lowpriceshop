<?php

namespace Tests\Feature\Accounts;

use App\Enums\Role;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\Auth\ResetPassword;
use App\Filament\Pages\Auth\VerifyEmail;
use App\Filament\Pages\Login;
use App\Filament\Pages\Register;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Mail\AccountSecurityMail;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\User;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Accounts\AccountRateLimiter;
use App\Services\Accounts\AccountSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Queue::fake();
        config(['account_security.response_ms' => 0, 'account_security.jitter_ms' => 0]);
    }

    private function signupData(array $overrides = []): array
    {
        return array_replace(['name' => 'Anna Kowalska', 'email' => 'anna@example.test', 'password' => 'Test-password-2026!', 'passwordConfirmation' => 'Test-password-2026!'], $overrides);
    }

    private function payload(User $user, string $purpose): array
    {
        $challenge = AccountChallenge::where('user_id', $user->id)->where('purpose', $purpose)->sole();

        return AccountMailDelivery::where('account_challenge_id', $challenge->id)->sole()->payload;
    }

    private function token(array $payload): string
    {
        parse_str(parse_url($payload['url'], PHP_URL_FRAGMENT), $values);

        return $values['token'];
    }

    private function wrongCode(string $code): string
    {
        return ((int) $code[0] + 1) % 10 . substr($code, 1);
    }

    public function test_signup_requires_mail_confirmation_and_stores_only_hashed_or_encrypted_secrets(): void
    {
        Livewire::test(Register::class)->fillForm($this->signupData(['email' => ' ANNA@EXAMPLE.TEST ']))
            ->set('data.role', 'admin')->set('data.email_verified_at', now()->toDateTimeString())
            ->call('register')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $user = User::where('email', 'anna@example.test')->sole();
        $this->assertSame(Role::User, $user->role);
        $this->assertNull($user->email_verified_at);
        $this->assertGuest();
        $payload = $this->payload($user, AccountChallenge::VERIFY);
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $payload['code']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $this->token($payload));
        $this->assertStringContainsString('/verify-email#token=', $payload['url']);
        $this->assertNull(parse_url($payload['url'], PHP_URL_QUERY));
        $raw = DB::table('account_mail_deliveries')->value('payload');
        foreach ([$payload['code'], $this->token($payload), $user->email] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
        $challenge = AccountChallenge::sole();
        $this->assertTrue(Hash::check($payload['code'], $challenge->code_hash));
        $this->assertSame(hash('sha256', $this->token($payload)), $challenge->token_hash);
        Mail::assertNothingSent();

        app(AccountMailOutbox::class)->processPending();
        Mail::assertSent(AccountSecurityMail::class, fn ($mail): bool => $mail->hasTo($user->email));
        $this->assertNull(AccountMailDelivery::sole()->payload);
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $payload['code']])->call('verify')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.pages.home-dashboard'));
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->get(route('filament.admin.pages.home-dashboard'))->assertOk();
        $this->assertSame('expired', app(AccountSecurity::class)->consume(AccountChallenge::VERIFY, token: $this->token($payload))['result']);
    }

    public function test_activation_link_in_another_browser_requires_the_account_password_first(): void
    {
        $user = User::factory()->unverified()->create();
        app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        $token = $this->token($this->payload($user, AccountChallenge::VERIFY));
        Livewire::test(VerifyEmail::class)->call('prepareLink', $token)->assertSet('linkReady', true)->call('verify')
            ->assertRedirect(route('filament.admin.auth.login'));
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertGuest();
        $this->assertStringNotContainsString($token, session(AccountSecurity::VERIFY_TOKEN));
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->assertGuest();
        Livewire::test(VerifyEmail::class)->assertSet('linkReady', true)->call('verify')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_wrong_codes_lock_after_the_configured_number_of_attempts(): void
    {
        $user = User::factory()->unverified()->create();
        $security = app(AccountSecurity::class);
        $security->issue($user, AccountChallenge::VERIFY);
        $code = $this->payload($user, AccountChallenge::VERIFY)['code'];
        for ($attempt = 1; $attempt <= config('account_security.max_attempts'); $attempt++) {
            $result = $security->consume(AccountChallenge::VERIFY, $user, $this->wrongCode($code));
            $this->assertSame($attempt === config('account_security.max_attempts') ? 'locked' : 'invalid', $result['result']);
        }
        $this->assertSame('locked', $security->consume(AccountChallenge::VERIFY, $user, $code)['result']);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_resend_cooldown_expiry_and_replacement_invalidate_old_links(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        $security = app(AccountSecurity::class);
        $security->issue($user, AccountChallenge::VERIFY);
        $old = $this->payload($user, AccountChallenge::VERIFY);
        $this->assertSame(60, $security->issue($user, AccountChallenge::VERIFY));
        $this->assertDatabaseCount('account_mail_deliveries', 1);
        $this->travel(61)->seconds();
        $this->assertSame(0, $security->issue($user, AccountChallenge::VERIFY));
        $new = $this->payload($user, AccountChallenge::VERIFY);
        $this->assertNotSame($this->token($old), $this->token($new));
        $this->assertNull($security->activeToken(AccountChallenge::VERIFY, $this->token($old)));
        $this->travel(11)->minutes();
        $this->assertSame('expired', $security->consume(AccountChallenge::VERIFY, $user, $new['code'])['result']);
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_password_reset_request_is_neutral_for_known_and_unknown_email_addresses(): void
    {
        $user = User::factory()->create(['email' => 'existing@example.test']);
        foreach ([' EXISTING@EXAMPLE.TEST ', 'unknown@example.test'] as $email) {
            Livewire::test(ForgotPassword::class)->fillForm(['email' => $email])->call('requestReset')
                ->assertHasNoFormErrors()->assertSet('requested', true)
                ->assertSee(__('If an account with this address exists, we have requested a password reset email.'));
        }
        $this->assertDatabaseCount('account_mail_deliveries', 1);
        $this->assertDatabaseCount('account_challenges', 1);
        $this->assertStringContainsString('/reset-password#token=', $this->payload($user, AccountChallenge::RESET)['url']);
        Mail::assertNothingSent();
    }

    public static function resetModes(): array
    {
        return [['code'], ['link']];
    }

    #[DataProvider('resetModes')]
    public function test_password_reset_is_single_use_accepts_long_passwords_and_revokes_sessions_and_api_tokens(string $mode): void
    {
        $user = User::factory()->create();
        $previousVersion = (int) $user->auth_version;
        $user->createToken('test-only', ['*']);
        app(AccountSecurity::class)->requestPasswordReset($user->email);
        $payload = $this->payload($user, AccountChallenge::RESET);
        $password = str_repeat('DługieHasło9!', 8);
        $form = Livewire::test(ResetPassword::class);
        if ($mode === 'link') {
            $form->call('prepareLink', $this->token($payload))->assertSet('linkReady', true);
        }
        $form->fillForm(['email' => $user->email, 'code' => $payload['code'], 'password' => $password, 'passwordConfirmation' => $password])
            ->call('resetPassword')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.login'));
        $current = $user->fresh();
        $this->assertTrue(Hash::check($password, $current->password));
        $this->assertSame($previousVersion + 1, $current->auth_version);
        $this->assertSame(0, $current->tokens()->count());
        $this->assertGuest();
        $this->assertSame('expired', app(AccountSecurity::class)->consume(AccountChallenge::RESET, token: $this->token($payload), password: $password)['result']);
        $this->actingAs($current)->withSession(['account.auth_version' => $previousVersion]);
        $this->get(route('filament.admin.pages.home-dashboard'))->assertRedirect(route('filament.admin.auth.login'));
        $this->assertGuest();
        $this->assertSame('password_changed', AccountMailDelivery::whereNull('account_challenge_id')->sole()->payload['type']);
    }

    public function test_unverified_accounts_cannot_bypass_activation_using_api_tokens(): void
    {
        $user = User::factory()->unverified()->create();
        $this->withToken($user->createToken('test-only', ['*'])->plainTextToken);
        foreach (['/api/products', '/api/tags', '/api/stores', '/api/product-sources', '/api/user', '/api/client-config'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_legacy_bcrypt_passwords_can_log_in_after_the_hash_algorithm_upgrade(): void
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy-password', PASSWORD_BCRYPT, ['cost' => 4])]);
        Livewire::test(Login::class)->fillForm(['email' => strtoupper($user->email), 'password' => 'legacy-password'])->call('authenticate')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame('argon2id', password_get_info($user->fresh()->password)['algoName']);
    }

    public function test_an_arbitrary_bearer_header_cannot_bypass_revocation_of_a_browser_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['account.auth_version' => -1])
            ->withHeader('Authorization', 'Bearer invalid-test-token');

        $this->get(route('filament.admin.pages.home-dashboard'))->assertRedirect(route('filament.admin.auth.login'));
        $this->assertGuest();
    }

    public function test_outbox_retries_without_logging_secrets_and_does_not_send_twice(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        $delivery = AccountMailDelivery::sole();
        $secret = $delivery->payload['code'];
        Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('Debug data: '.$secret));
        Log::spy();
        $outbox = app(AccountMailOutbox::class);
        $this->assertFalse($outbox->deliver($delivery->id));
        $this->assertSame('retry', $delivery->fresh()->status);
        Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context): bool => $level === 'warning' && $context['event'] === 'mail.retry' && ! str_contains(json_encode($context), $secret))->once();
        $this->travel(61)->seconds();
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        Mail::fake();
        $this->assertTrue($outbox->deliver($delivery->id));
        $this->assertFalse($outbox->deliver($delivery->id));
        Mail::assertSentCount(1);
        $this->assertNull($delivery->fresh()->payload);
    }

    public function test_outbox_skips_expired_challenges_and_respects_an_active_delivery_lock(): void
    {
        $this->freezeTime();
        $user = User::factory()->unverified()->create();
        app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        $delivery = AccountMailDelivery::sole();
        $delivery->update(['status' => 'processing', 'locked_at' => now(), 'lock_token' => '00000000-0000-0000-0000-000000000001']);
        $this->assertFalse(app(AccountMailOutbox::class)->deliver($delivery->id));
        $this->travel(11)->minutes();
        $this->assertFalse(app(AccountMailOutbox::class)->deliver($delivery->id));
        $this->assertSame('cancelled', $delivery->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_email_change_keeps_the_old_address_until_confirmation_and_requires_current_password(): void
    {
        $user = User::factory()->create();
        $oldEmail = $user->email;
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['email' => 'next@example.test'])->call('save')->assertHasFormErrors(['current_password']);
        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['email' => 'next@example.test', 'current_password' => 'password'])->call('save')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $this->assertSame($oldEmail, $user->fresh()->email);
        $this->assertSame('next@example.test', $user->fresh()->pending_email);
        $code = $this->payload($user, AccountChallenge::VERIFY)['code'];
        $this->actingAs($user->fresh());
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $code])->call('verify')->assertHasNoFormErrors();
        $this->assertSame('next@example.test', $user->fresh()->email);
        $this->assertNull($user->fresh()->pending_email);
        $notices = AccountMailDelivery::whereNull('account_challenge_id')->get()->pluck('payload');
        $this->assertCount(2, $notices);
        $this->assertSame(['email_change_requested', 'email_changed'], $notices->pluck('type')->all());
        $this->assertSame([$oldEmail, $oldEmail], $notices->pluck('email')->all());
    }

    public static function invalidSignupValues(): array
    {
        return [
            'name control character' => [['name' => "Anna\nKowalska"], 'name'],
            'name too long' => [['name' => str_repeat('a', 121)], 'name'],
            'password too short' => [['password' => '12345678901', 'passwordConfirmation' => '12345678901'], 'password'],
            'password too long' => [['password' => str_repeat('a', 129), 'passwordConfirmation' => str_repeat('a', 129)], 'password'],
        ];
    }

    #[DataProvider('invalidSignupValues')]
    public function test_signup_rejects_invalid_values(array $data, string $field): void
    {
        Livewire::test(Register::class)->fillForm($this->signupData($data))->call('register')->assertHasFormErrors([$field]);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('account_challenges', 0);
    }

    public function test_forgot_password_and_login_have_configurable_limits_and_normalized_email_keys(): void
    {
        config(['account_security.limits.reset' => 2, 'account_security.limits.login' => 2]);
        $user = User::factory()->create();
        $limiter = app(AccountRateLimiter::class);
        $this->assertSame($limiter->keys('test', strtoupper($user->email)), $limiter->keys('test', $user->email));
        $this->assertStringNotContainsString($user->email, implode('', $limiter->keys('test', $user->email)));
        for ($i = 0; $i < 2; $i++) {
            Livewire::test(ForgotPassword::class)->fillForm(['email' => $user->email])->call('requestReset')->assertHasNoFormErrors();
        }
        Livewire::test(ForgotPassword::class)->fillForm(['email' => $user->email])->call('requestReset')->assertHasFormErrors(['email']);
        for ($i = 0; $i < 2; $i++) {
            Livewire::test(Login::class)->fillForm(['email' => strtoupper($user->email), 'password' => 'incorrect'])->call('authenticate')->assertHasFormErrors(['email']);
        }
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate')->assertHasFormErrors(['email']);
        $this->assertGuest();
    }

    public function test_authentication_messages_render_in_polish_and_english(): void
    {
        foreach (['pl' => 'Kod aktywacyjny', 'en' => 'Activation code'] as $locale => $title) {
            $mail = new AccountSecurityMail([
                'type' => AccountChallenge::VERIFY, 'email' => 'render@example.test', 'locale' => $locale,
                'code' => '123456', 'url' => rtrim(config('app.url'), '/').'/reset#token='.str_repeat('a', 64), 'minutes' => 10,
            ]);
            $html = $mail->render();
            $this->assertStringContainsString('<html lang="'.$locale.'">', $html);
            $this->assertStringContainsString($title, $html);
            $this->assertStringContainsString('123456', $html);
            $this->assertStringContainsString('#token=', $html);
            $this->assertStringNotContainsString('Koleo', $html);
        }
    }

    public function test_production_mail_cannot_fall_back_to_logging_activation_secrets(): void
    {
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        config(['mail.default' => 'failover']);
        $this->expectException(RuntimeException::class);
        app(AccountMailOutbox::class)->ensureMailAvailable();
    }
}
