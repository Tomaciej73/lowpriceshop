<?php

namespace Tests\Feature\Diagnostics;

use App\Filament\Pages\Auth\VerifyEmail;
use App\Livewire\AccountMailStatus;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\User;
use App\Services\Accounts\AccountSecurity;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Mail\MailDeliveryFailure;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class MailBusinessLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        config(['account_security.response_ms' => 0, 'account_security.jitter_ms' => 0]);
    }

    public function test_unknown_account_explains_why_no_message_was_created_in_operator_logs(): void
    {
        Log::spy();
        app(AccountSecurity::class)->requestPasswordReset('missing@example.test');
        $this->assertDatabaseCount('account_mail_deliveries', 0);
        Log::shouldHaveReceived('debug')->withArgs(fn ($message, $context) => $context['event'] === 'account.reset_lookup')->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context['event'] === 'account.reset_skipped' && $context['reason'] === 'account_not_found' && !str_contains($message, 'missing@example.test'))->once();
    }

    public function test_legacy_mixed_case_email_is_found_and_cooldown_has_a_clear_log_reason(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['email' => 'Legacy@Example.Test']);
        Log::spy();
        $security = app(AccountSecurity::class);
        $security->requestPasswordReset(' LEGACY@EXAMPLE.TEST ');
        $security->requestPasswordReset('legacy@example.test');
        $this->assertDatabaseCount('account_mail_deliveries', 1);
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => ($context['event'] ?? '') === 'account.reset_queued' && $context['user_id'] === $user->id)->once();
        Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => $context['event'] === 'account.mail_cooldown' && $context['retry_after_seconds'] === 60)->once();
    }

    public function test_smtp_details_keep_the_server_reason_but_hide_private_data(): void
    {
        config(['mail.mailers.smtp.password' => 'private-smtp-test-password']);
        $result = MailDeliveryFailure::describe(new RuntimeException('550 5.7.1 Sender not authorized: user@example.test password=private-smtp-test-password code=923456'));
        $this->assertStringContainsString('Sender not authorized', $result['details']);
        foreach (['user@example.test', 'private-smtp-test-password', '923456'] as $value) {
            $this->assertStringNotContainsString($value, $result['details']);
        }
    }

    public function test_sent_status_is_only_a_five_second_toast_without_a_persistent_card_or_reference(): void
    {
        $user = User::factory()->unverified()->create();
        $security = app(AccountSecurity::class);
        $security->issue($user, AccountChallenge::VERIFY);
        $security->rememberPending($user);
        AccountMailDelivery::sole()->update(['status' => 'sent']);
        Livewire::test(AccountMailStatus::class)->assertSet('status', 'sent')
            ->assertDontSee(__('Email sent. Check your inbox.'))
            ->assertDontSee(__('Delivery reference: :id', ['id' => 1]))
            ->assertNotified(Notification::make()->title(__('Email sent. Check your inbox.'))->success()->duration(5000));
    }

    public function test_invalid_code_toast_has_no_request_identifier_and_expires_after_five_seconds(): void
    {
        $user = User::factory()->unverified()->create();
        $security = app(AccountSecurity::class);
        $security->rememberPending($user);
        $security->issue($user, AccountChallenge::VERIFY);
        $payload = AccountMailDelivery::sole()->payload;
        $wrongCode = ((int) $payload['code'][0] + 1) % 10 . substr($payload['code'], 1);
        Context::add('request_id', '12345678-1234-4234-8234-123456789012');
        try {
            Livewire::test(VerifyEmail::class)->fillForm(['code' => $wrongCode])->call('verify')->assertHasFormErrors(['code'])
                ->assertNotified(Notification::make()->title(__('Check the form'))->body(__('The code is incorrect.'))->warning()->duration(5000));
        } finally {
            Context::forget('request_id');
        }
    }

    public function test_cancelled_transport_does_not_mark_email_as_sent(): void
    {
        $user = User::factory()->unverified()->create();
        app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        $delivery = AccountMailDelivery::sole();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.from.address' => 'sender@example.test']);
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        Mail::shouldReceive('send')->once()->andReturnNull();
        $this->assertFalse(app(AccountMailOutbox::class)->deliver($delivery->id));
        $this->assertSame('retry', $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->sent_at);
        $this->assertSame('mail_not_sent', $delivery->fresh()->last_error_code);
    }
}
