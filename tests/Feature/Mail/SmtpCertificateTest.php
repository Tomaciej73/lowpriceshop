<?php

namespace Tests\Feature\Mail;

use App\Console\Commands\CheckSmtpCertificate;
use App\Enums\NotificationMethods;
use App\Filament\Pages\AppSettingsPage;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Helpers\NotificationsHelper;
use App\Services\Helpers\ScheduleHelper;
use App\Services\Mail\SmtpCertificateMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SmtpCertificateTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private ?Process $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cenowiec-smtp-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->directory);
        Storage::fake('local');
        config([
            'mail.default' => 'smtp',
            'mail.tls_check.certificate_path' => 'mail/server.pem',
            'mail.tls_check.warning_days' => 14,
        ]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function startServer(string $mode = 'starttls', bool $trusted = true, string $peerName = 'smtp.example.test'): void
    {
        $caKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $caCsr = openssl_csr_new(['commonName' => 'Test CA'], $caKey, ['digest_alg' => 'sha256']);
        $ca = openssl_csr_sign($caCsr, null, $caKey, 2, ['x509_extensions' => 'v3_ca', 'digest_alg' => 'sha256']);
        openssl_x509_export_to_file($ca, $this->directory.'/ca.pem');

        $extensions = $this->directory.'/openssl.cnf';
        File::put($extensions, "[req]\ndistinguished_name=dn\n[dn]\n[server]\nsubjectAltName=DNS:smtp.example.test\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n");
        $serverKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'smtp.example.test'], $serverKey, ['digest_alg' => 'sha256']);
        $serverCertificate = openssl_csr_sign($csr, $ca, $caKey, 1, ['config' => $extensions, 'x509_extensions' => 'server', 'digest_alg' => 'sha256']);
        openssl_x509_export_to_file($serverCertificate, $this->directory.'/server.pem');
        openssl_pkey_export_to_file($serverKey, $this->directory.'/server.key');

        $this->server = new Process([PHP_BINARY, base_path('tests/Fixtures/smtp-tls-server.php'), $this->directory.'/server.pem', $this->directory.'/server.key', $mode, $this->directory.'/commands.json']);
        $this->server->setTimeout(20);
        $this->server->start();
        $this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, '127.0.0.1:'));
        $address = trim($this->server->getOutput());
        $port = (int) substr(strrchr($address, ':'), 1);
        $this->assertGreaterThan(0, $port, $this->server->getErrorOutput());

        config(['mail.mailers.smtp' => [
            'transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $port,
            'scheme' => $mode === 'implicit' ? 'smtps' : 'smtp',
            'username' => 'never-send-this-user', 'password' => 'never-send-this-password',
            'verify_peer' => true, 'require_tls' => true, 'timeout' => 5,
            'local_domain' => 'client.example.test', 'peer_name' => $peerName,
            'ca_file' => $trusted ? $this->directory.'/ca.pem' : 'certs/smtp-ca.pem',
        ]]);
    }

    public function test_both_provided_ca_certificates_are_valid_and_self_signed(): void
    {
        preg_match_all('~-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----~s', File::get(base_path('certs/smtp-ca.pem')), $certificates);
        $this->assertCount(2, $certificates[0]);
        foreach ($certificates[0] as $pem) {
            $certificate = openssl_x509_read($pem);
            $this->assertNotFalse($certificate);
            $this->assertSame(1, openssl_x509_verify($certificate, openssl_pkey_get_public($certificate)));
            $this->assertStringContainsString('CA:TRUE', openssl_x509_parse($certificate)['extensions']['basicConstraints']);
        }
    }

    public static function encryptedModes(): array
    {
        return [['starttls'], ['implicit']];
    }

    #[DataProvider('encryptedModes')]
    public function test_check_downloads_a_verified_certificate_without_authenticating(string $mode): void
    {
        $this->startServer($mode);
        $result = app(SmtpCertificateMonitor::class)->check();
        $this->server->wait();
        $commands = json_decode(File::get($this->directory.'/commands.json'), true);
        $this->assertStringNotContainsString('AUTH', implode(' ', $commands));
        $this->assertStringNotContainsString('MAIL FROM', implode(' ', $commands));
        $this->assertStringNotContainsString('never-send', implode(' ', $commands));
        $this->assertContains('QUIT', $commands);
        $this->assertSame('smtp.example.test', $result['peer_name']);
        $this->assertStringStartsWith('TLS', $result['protocol']);
        Storage::disk('local')->assertExists('mail/server.pem');
        $this->assertSame(File::get($this->directory.'/server.pem'), Storage::disk('local')->get('mail/server.pem'));
        $this->assertSame($result, json_decode(Storage::disk('local')->get('mail/server.pem.json'), true));
    }

    public static function invalidConnections(): array
    {
        return [
            'untrusted CA' => ['starttls', false, 'smtp.example.test'],
            'incorrect name' => ['starttls', true, 'another.example.test'],
            'no STARTTLS' => ['plaintext', true, 'smtp.example.test'],
        ];
    }

    #[DataProvider('invalidConnections')]
    public function test_failed_verification_preserves_the_previous_certificate(string $mode, bool $trusted, string $peerName): void
    {
        $this->startServer($mode, $trusted, $peerName);
        Storage::disk('local')->put('mail/server.pem', 'previous certificate');
        try {
            app(SmtpCertificateMonitor::class)->check();
            $this->fail('Invalid SMTP TLS was accepted');
        } catch (RuntimeException) {
            $this->assertSame('previous certificate', Storage::disk('local')->get('mail/server.pem'));
        }
    }

    public function test_the_actual_laravel_mailer_uses_the_custom_ca_and_requires_starttls(): void
    {
        $this->startServer();
        config(['mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null]);
        Mail::purge('smtp');
        $transport = Mail::mailer('smtp')->getSymfonyTransport();
        $this->assertSame($this->directory.'/ca.pem', $transport->getStream()->getStreamOptions()['ssl']['cafile']);
        $transport->start();
        $transport->stop();
        $this->server->wait();
        $this->assertContains('STARTTLS', json_decode(File::get($this->directory.'/commands.json'), true));
    }

    public function test_the_actual_mailer_rejects_a_server_without_starttls(): void
    {
        $this->startServer('plaintext');
        config(['mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null]);
        Mail::purge('smtp');
        $this->expectException(\Symfony\Component\Mailer\Exception\TransportExceptionInterface::class);
        Mail::mailer('smtp')->getSymfonyTransport()->start();
    }

    public function test_command_logs_a_polish_warning_before_certificate_expiry(): void
    {
        Log::spy();
        $this->mock(SmtpCertificateMonitor::class)->shouldReceive('check')->once()->andReturn([
            'host' => 'smtp.example.test', 'expires_at' => '2030-01-02T00:00:00Z', 'days_remaining' => 2,
        ]);
        $this->artisan(CheckSmtpCertificate::COMMAND)->assertSuccessful();
        Log::shouldHaveReceived('info')->once();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'wkrótce wygaśnie'))->once();
    }

    public function test_command_reports_a_failed_check_in_polish(): void
    {
        Log::spy();
        $this->mock(SmtpCertificateMonitor::class)->shouldReceive('check')->once()->andThrow(new RuntimeException('Nieprawidłowy certyfikat testowy.'));
        $this->artisan(CheckSmtpCertificate::COMMAND)->assertFailed();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'Kontrola certyfikatu SMTP nie powiodła się.')->once();
    }

    public function test_the_nightly_schedule_is_configurable_and_protected_against_overlaps(): void
    {
        config(['mail.tls_check.enabled' => true, 'mail.tls_check.schedule' => '27 4 * * *', 'app.timezone' => 'Europe/Warsaw']);
        $schedule = new Schedule;
        ScheduleHelper::registerSchedule($schedule);
        $event = collect($schedule->events())->first(fn ($event): bool => str_contains($event->command ?? '', CheckSmtpCertificate::COMMAND));
        $this->assertSame('27 4 * * *', $event->expression);
        $this->assertSame('Europe/Warsaw', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    public function test_saved_notification_settings_select_the_correct_transport_scheme(): void
    {
        NotificationsHelper::setSetting(NotificationMethods::Mail, value: [
            'enabled' => true, 'smtp_host' => 'smtp.example.test', 'smtp_port' => 587,
            'smtp_user' => 'test-only', 'smtp_password' => 'test-only', 'encryption' => 'tls',
        ]);
        app()->getProvider(AppServiceProvider::class)->boot();
        $this->assertSame('smtp', config('mail.mailers.smtp.scheme'));
        $this->assertTrue(config('mail.mailers.smtp.require_tls'));
        NotificationsHelper::setSetting(NotificationMethods::Mail, 'encryption', 'ssl');
        app()->getProvider(AppServiceProvider::class)->boot();
        $this->assertSame('smtps', config('mail.mailers.smtp.scheme'));
    }

    public function test_admin_saves_starttls_settings_and_restarts_the_worker_configuration(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(AppSettingsPage::class)->fillForm([
            'notification_services.mail.enabled' => true,
            'notification_services.mail.smtp_host' => 'smtp.example.test',
            'notification_services.mail.smtp_port' => 587,
            'notification_services.mail.encryption' => 'tls',
            'notification_services.mail.from_address' => 'sender@example.test',
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame('tls', NotificationsHelper::getSetting(NotificationMethods::Mail, 'encryption'));
        $this->assertNotNull(cache()->get('illuminate:queue:restart'));
    }
}
