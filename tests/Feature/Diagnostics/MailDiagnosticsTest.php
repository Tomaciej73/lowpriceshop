<?php

namespace Tests\Feature\Diagnostics;

use App\Enums\Role;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\AppSettingsPage;
use App\Livewire\AccountMailStatus;
use App\Logging\RedactSensitiveData;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\User;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Accounts\AccountSecurity;
use App\Services\Diagnostics\MailDiagnostics;
use App\Services\Mail\MailDeliveryFailure;
use App\Services\Mail\SmtpCertificateMonitor;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Monolog\LogRecord;
use Monolog\Level;
use Monolog\Handler\StreamHandler;
use App\Logging\ContainerLogFormatter;
use App\Logging\ConfigureSafeLogging;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MailDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
    }

    public function test_request_logs_identify_the_actor_and_trace_without_logging_form_or_query_data(): void
    {
        config(['diagnostics.audit_requests' => true]);
        Route::post('/diagnostic-test', fn () => response('OK'))->name('diagnostic.test');
        $user = User::factory()->create();
        Log::spy();
        $response = $this->actingAs($user)->post('/diagnostic-test?token=do-not-log', ['password' => 'private-test-password', 'email' => 'private@example.test']);
        $response->assertOk()->assertHeader('X-Request-ID');
        $id = $response->headers->get('X-Request-ID');
        $this->assertTrue(Str::isUuid($id));
        Log::shouldHaveReceived('log')->withArgs(fn ($level, $message, $context) => $level === 'info' && $context['actor_id'] === $user->id && $context['request_id'] === $id && $context['route'] === 'diagnostic.test' && ! str_contains(json_encode($context), 'private'))->once();
        Route::get('/diagnostic-error', fn () => throw new RuntimeException('test-only request failure'))->name('diagnostic.error');
        $this->get('/diagnostic-error')->assertStatus(500)->assertHeader('X-Request-ID');
    }

    public function test_changes_are_audited_after_commit_and_rolled_back_changes_are_not_recorded(): void
    {
        config(['diagnostics.audit_models' => true]);
        Log::spy();
        $user = DB::transaction(fn () => User::factory()->create());
        try {
            DB::transaction(function () { User::factory()->create(); throw new RuntimeException('test rollback'); });
        } catch (RuntimeException) {}
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => ($context['event'] ?? '') === 'model.created' && $context['entity_id'] === $user->id)->once();
        Log::shouldHaveReceived('info')->once();
    }

    public function test_log_processor_redacts_nested_secrets_and_keeps_trace_identifiers(): void
    {
        config(['mail.mailers.smtp.password' => 'smtp-test-secret']);
        $id = '12345678-1234-4234-8234-123456789012';
        $record = new LogRecord(new \DateTimeImmutable, 'test', Level::Error, 'SMTP smtp-test-secret user@example.test https://example.test/reset#token='.str_repeat('a', 64), [
            'request_id' => $id, 'actor_id' => 42, 'nested' => ['password' => 'private-password', 'code' => '923456', 'payload' => ['message' => 'private']],
            'exception' => new RuntimeException('AUTH PLAIN dXNlcjpwYXNzd29yZA=='),
        ]);
        $safe = (new RedactSensitiveData)($record);
        $json = json_encode([$safe->message, $safe->context]);
        foreach (['smtp-test-secret', 'user@example.test', str_repeat('a', 64), 'private-password', '923456', 'dXNlcjpwYXNzd29yZA=='] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame($id, $safe->context['request_id']);
        $this->assertSame(42, $safe->context['actor_id']);
    }

    public function test_container_logger_outputs_all_diagnostic_levels_and_can_switch_to_json(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'console-log-test-');
        config(['diagnostics.log_format' => 'pretty', 'diagnostics.colorize' => false, 'diagnostics.show_context' => true, 'diagnostics.single_line' => true, 'diagnostics.time_format' => 'Y-m-d H:i:s']);
        config(['logging.channels.diagnostic-test' => ['driver' => 'monolog', 'handler' => StreamHandler::class, 'with' => ['stream' => $path], 'level' => 'debug', 'formatter' => ContainerLogFormatter::class, 'tap' => [ConfigureSafeLogging::class]]]);
        $logger = Log::channel('diagnostic-test');
        try {
            foreach (['debug', 'info', 'warning', 'error'] as $level) {
                $logger->$level('Zdarzenie diagnostyczne.', ['event' => 'test.event', 'password' => 'secret-for-test']);
            }
            $content = file_get_contents($path);
            foreach (['DEBUG', 'INFO', 'WARN', 'ERROR'] as $level) {
                $this->assertStringContainsString('['.$level.']', $content);
            }
            $this->assertStringNotContainsString('secret-for-test', $content);
            config(['diagnostics.log_format' => 'json']);
            $logger->info('Wpis JSON.', ['actor_id' => 42]);
            $lines = array_filter(explode("\n", trim(file_get_contents($path))));
            $json = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('INFO', $json['level_name']);
            $this->assertSame(42, $json['context']['actor_id']);
        } finally {
            $logger->getLogger()->close();
            unlink($path);
        }
    }

    public static function mailFailures(): array
    {
        return [
            ['535 Authentication failed', 'smtp_authentication'],
            ['SSL certificate verify failed', 'smtp_certificate'],
            ['STARTTLS required', 'smtp_tls_required'],
            ['php_network_getaddresses getaddrinfo failed', 'smtp_dns'],
            ['Connection timed out', 'smtp_timeout'],
            ['Connection refused', 'smtp_connection'],
            ['550 relay denied', 'smtp_rejected'],
        ];
    }

    #[DataProvider('mailFailures')]
    public function test_smtp_failures_have_safe_polish_diagnostic_reasons(string $message, string $code): void
    {
        $failure = MailDeliveryFailure::describe(new RuntimeException($message.' user@example.test password=private-token code=923456'));
        $this->assertSame($code, $failure['error_code']);
        $this->assertStringNotContainsString('private-token', json_encode($failure));
        $this->assertStringNotContainsString('user@example.test', json_encode($failure));
        $this->assertNotSame('mail_delivery_error', $failure['error_code']);
    }

    public function test_failed_delivery_records_a_safe_reason_and_a_request_reference(): void
    {
        $user = User::factory()->unverified()->create();
        $requestId = (string) Str::uuid();
        Context::add('request_id', $requestId);
        app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        $delivery = AccountMailDelivery::sole();
        $this->assertSame($requestId, $delivery->request_id);
        $code = $delivery->payload['code'];
        Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('535 Authentication failed '.$code.' smtp-test-secret'));
        $this->assertFalse(app(AccountMailOutbox::class)->deliver($delivery->id));
        $delivery->refresh();
        $this->assertSame('retry', $delivery->status);
        $this->assertSame('smtp_authentication', $delivery->last_error_code);
        $this->assertStringNotContainsString($code, $delivery->last_error_reason);
        $this->assertStringNotContainsString('smtp-test-secret', $delivery->last_error_reason);
        Context::forget('request_id');
    }

    public function test_delivery_status_is_scoped_to_the_pending_account_and_shows_warning_and_success_toasts(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $security = app(AccountSecurity::class);
        $security->issue($user, AccountChallenge::VERIFY);
        $security->issue($other, AccountChallenge::VERIFY);
        $security->rememberPending($user);
        $delivery = AccountMailDelivery::where('user_id', $user->id)->sole();
        $component = Livewire::test(AccountMailStatus::class)->assertSet('deliveryId', $delivery->id)->assertSet('status', 'pending');
        $delivery->update(['status' => 'retry']);
        $component->call('refreshStatus')->assertSet('status', 'retry')->assertNotified(Notification::make()->title(__('The message could not be sent yet. We will retry automatically.'))->warning()->duration(5000));
        $delivery->update(['status' => 'sent']);
        $component->call('refreshStatus')->assertSet('status', 'sent')->assertDontSee(__('Delivery reference: :id', ['id' => $delivery->id]))
            ->assertDontSee(__('Email sent. Check your inbox.'))
            ->assertNotified(Notification::make()->title(__('Email sent. Check your inbox.'))->success()->duration(5000));
        $this->app['auth']->forgetGuards();
        session()->forget([AccountSecurity::PENDING_USER, AccountSecurity::PENDING_VERSION]);
        $component->call('refreshStatus')->assertSet('deliveryId', null)->assertSet('status', '');
    }

    public function test_global_mail_configuration_failure_is_reported_identically_for_known_and_unknown_accounts(): void
    {
        User::factory()->create(['email' => 'known@example.test']);
        Mail::swap(new \Illuminate\Mail\MailManager(app()));
        config(['mail.default' => 'log']);
        foreach (['known@example.test', 'unknown@example.test'] as $email) {
            Livewire::test(ForgotPassword::class)->fillForm(['email' => $email])->call('requestReset')
                ->assertHasFormErrors(['email'])->assertNotified(__('The operation could not be completed'));
        }
        $report = app(MailDiagnostics::class)->report();
        $this->assertStringContainsString('MAIL_MAILER=smtp', implode(' ', $report['ostrzezenia']));
    }

    public function test_diagnostic_export_excludes_credentials_and_old_log_secrets(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'diagnostic-test-');
        file_put_contents($path, 'password="old-test-password" user@example.test code=923456');
        config(['logging.default' => 'single', 'logging.channels.stack.channels' => ['single'], 'logging.channels.single.path' => $path, 'mail.mailers.smtp.password' => 'smtp-test-secret', 'mail.mailers.smtp.username' => 'private-login']);
        try {
            $export = app(MailDiagnostics::class)->export();
            foreach (['smtp-test-secret', 'private-login', 'old-test-password', 'user@example.test', '923456'] as $secret) {
                $this->assertStringNotContainsString($secret, $export);
            }
            $this->assertStringContainsString('Ostatnie wpisy', $export);
        } finally {
            unlink($path);
        }
    }

    public function test_administrator_can_check_tls_without_sending_any_email(): void
    {
        $user = User::factory()->create(['role' => Role::Admin]);
        $this->mock(SmtpCertificateMonitor::class)->shouldReceive('check')->once()->andReturn(['expires_at' => now()->addYear()->toIso8601String(), 'days_remaining' => 365]);
        $this->actingAs($user);
        Livewire::test(AppSettingsPage::class)->call('checkMailConfiguration')->assertNotified(__('SMTP and TLS configuration is valid'));
        Mail::assertNothingSent();
    }

    public function test_smtp_authentication_probe_starts_and_stops_transport_without_sending_a_message(): void
    {
        $smtp = ['username' => 'smtp-test-user', 'password' => 'smtp-test-password'];
        $transport = \Mockery::mock(\Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport::class);
        $stream = \Mockery::mock(\Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream::class);
        $stream->shouldReceive('getDebug')->once()->andReturn("[test] < 235 2.7.0 Authentication successful\r\n");
        $transport->shouldReceive('getStream')->once()->andReturn($stream);
        $transport->shouldReceive('start')->once();
        $transport->shouldReceive('stop')->once();
        $factory = $this->mock(\App\Services\Mail\SmtpTransportFactory::class);
        $factory->shouldReceive('configuration')->once()->andReturn($smtp);
        $factory->shouldReceive('create')->once()->with($smtp)->andReturn($transport);
        $report = app(MailDiagnostics::class)->report(checkAuthentication: true);
        $this->assertSame('poprawny', $report['logowanie_smtp']['wynik']);
        $this->assertFalse($report['logowanie_smtp']['wiadomosc_wyslana']);
        Mail::assertNothingSent();
    }

    public function test_password_without_username_is_a_configuration_error_before_any_authentication_attempt(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => 'private-test-password']);
        $factory = $this->partialMock(\App\Services\Mail\SmtpTransportFactory::class);
        $factory->shouldNotReceive('create');
        $report = app(MailDiagnostics::class)->report(checkAuthentication: true);
        $this->assertSame('blad', $report['logowanie_smtp']['wynik']);
        $this->assertStringContainsString('brakuje loginu', implode(' ', $report['ostrzezenia']));
        $this->assertStringNotContainsString('private-test-password', json_encode($report));
        Mail::assertNothingSent();
    }

    public function test_anonymous_smtp_is_not_reported_as_successful_authentication(): void
    {
        config(['mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null]);
        $this->partialMock(\App\Services\Mail\SmtpTransportFactory::class)->shouldNotReceive('create');
        $report = app(MailDiagnostics::class)->report(checkAuthentication: true);
        $this->assertSame('pominieto', $report['logowanie_smtp']['wynik']);
        $this->assertFalse($report['logowanie_smtp']['konto_ustawione']);
    }

    public function test_report_includes_test_notification_failures_that_do_not_use_the_account_outbox(): void
    {
        \Yoeriboven\LaravelLogDb\Models\LogMessage::create(['level' => 400, 'level_name' => 'ERROR', 'message' => 'Test SMTP failed', 'logged_at' => now(),
            'context' => ['event' => 'notification.test_failed', 'actor_id' => 7, 'service' => 'mail', 'reason' => 'Nadawca odrzucony',
                'smtp_reply' => 550, 'details' => 'Sender not authorized: user@example.test password=private-test-password'], 'extra' => []]);
        $report = app(MailDiagnostics::class)->report();
        $this->assertSame(550, $report['ostatnie_bledy_powiadomien'][0]['odpowiedz_smtp']);
        $this->assertSame('Nadawca odrzucony', $report['ostatnie_bledy_powiadomien'][0]['przyczyna']);
        $this->assertStringNotContainsString('private-test-password', json_encode($report));
        $this->assertStringNotContainsString('user@example.test', json_encode($report));
    }
}
