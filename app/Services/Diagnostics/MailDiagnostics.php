<?php

namespace App\Services\Diagnostics;

use App\Logging\RedactSensitiveData;
use App\Models\AccountMailDelivery;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Helpers\NotificationsHelper;
use App\Services\Mail\MailDeliveryFailure;
use App\Services\Mail\SmtpCertificateMonitor;
use App\Services\Mail\SmtpTransportFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Yoeriboven\LaravelLogDb\Models\LogMessage;

class MailDiagnostics
{
    public function report(bool $checkTls = false, bool $checkAuthentication = false): array
    {
        $smtp = app(SmtpTransportFactory::class)->configuration();
        $ca = $smtp['ca_file'] ?? null;
        if (filled($ca) && ! preg_match('~^(?:[A-Za-z]:[\\\\/]|[\\\\/])~', $ca)) {
            $ca = base_path($ca);
        }
        $report = [
            'czas' => now()->toIso8601String(),
            'wersja_aplikacji' => config('app.version'),
            'konfiguracja_w_pamieci_podrecznej' => app()->configurationIsCached(),
            'poczta' => [
                'transport' => config('mail.default'),
                'zrodlo_konfiguracji' => NotificationsHelper::isEnabled('mail') ? 'panel' : 'env',
                'serwer' => $smtp['host'] ?? null,
                'port' => $smtp['port'] ?? null,
                'tryb' => $smtp['scheme'] ?? null,
                'nazwa_weryfikowanego_serwera' => ($smtp['peer_name'] ?? null) ?: ($smtp['host'] ?? null),
                'login_ustawiony' => filled($smtp['username'] ?? null),
                'haslo_ustawione' => filled($smtp['password'] ?? null),
                'nadawca_ustawiony' => filled(config('mail.from.address')),
                'weryfikacja_certyfikatu' => $smtp['verify_peer'] ?? null,
                'wymagany_tls' => $smtp['require_tls'] ?? null,
                'wlasny_ca_czytelny' => $ca ? is_readable($ca) : null,
            ],
            'logowanie' => ['kanal' => config('logging.default'), 'kanaly_stosu' => config('logging.channels.stack.channels'), 'poziom' => config('logging.channels.stderr.level'), 'format_kontenera' => config('diagnostics.log_format'), 'audyt_http' => config('diagnostics.audit_requests'), 'audyt_zmian' => config('diagnostics.audit_models')],
            'kolejka' => ['polaczenie' => config('queue.default'), 'ostatni_sygnal_procesu' => Cache::get('diagnostics:queue:last_loop'), 'ostatnie_uruchomienie_wysylki_z_harmonogramu' => Cache::get('diagnostics:mail-schedule:last_run')],
            'ostrzezenia' => [],
        ];
        try {
            app(AccountMailOutbox::class)->ensureMailAvailable();
            if (config('mail.default') === 'smtp') { SmtpTransportFactory::assertCredentialsComplete($smtp); }
        } catch (Throwable $e) {
            $report['ostrzezenia'][] = MailDeliveryFailure::describe($e)['reason'];
        }
        if (Schema::hasTable('account_mail_deliveries')) {
            $report['wysylki'] = AccountMailDelivery::select('status')->selectRaw('count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
            if (Schema::hasColumn('account_mail_deliveries', 'last_error_code')) {
                $report['ostatnie_bledy'] = AccountMailDelivery::whereNotNull('last_error_code')->latest('updated_at')->limit(5)
                    ->get(['id', 'request_id', 'user_id', 'status', 'attempts', 'available_at', 'last_error_code', 'last_error_reason'])->toArray();
            } else {
                $report['ostrzezenia'][] = 'Brakuje migracji diagnostyki wysyłki. Zaktualizuj bazę danych.';
            }
        } else {
            $report['ostrzezenia'][] = 'Brakuje tabeli skrzynki nadawczej. Sprawdź wykonanie migracji.';
        }
        $logModel = new LogMessage;
        if (Schema::connection($logModel->getConnectionName())->hasTable($logModel->getTable())) {
            $report['ostatnie_bledy_powiadomien'] = LogMessage::query()->where('context', 'like', '%notification.test_failed%')
                ->latest('id')->limit(5)->get()->map(fn (LogMessage $entry) => [
                    'id' => $entry->id, 'czas' => $entry->logged_at?->toIso8601String(), 'konto' => data_get($entry->context, 'actor_id'),
                    'usluga' => data_get($entry->context, 'service'), 'przyczyna' => data_get($entry->context, 'reason'),
                    'odpowiedz_smtp' => data_get($entry->context, 'smtp_reply'), 'szczegoly' => data_get($entry->context, 'details'),
                ])->all();
        }
        if (config('queue.default') === 'database') {
            $connection = config('queue.connections.database.connection');
            $table = config('queue.connections.database.table');
            $report['kolejka']['oczekujace_zadania'] = Schema::connection($connection)->hasTable($table) ? DB::connection($connection)->table($table)->count() : null;
        }
        if ($checkTls) {
            try {
                // This probe performs EHLO/STARTTLS/QUIT. It never authenticates or sends a message.
                $certificate = app(SmtpCertificateMonitor::class)->check();
                $report['tls'] = ['wynik' => 'poprawny', 'wazny_do' => $certificate['expires_at'], 'pozostalo_dni' => $certificate['days_remaining']];
            } catch (Throwable $e) {
                $report['tls'] = ['wynik' => 'blad', ...MailDeliveryFailure::describe($e)];
                $report['ostrzezenia'][] = $report['tls']['reason'];
            }
        }
        if ($checkAuthentication) {
            $transport = null;
            try {
                SmtpTransportFactory::assertCredentialsComplete($smtp);
                if (blank($smtp['username'] ?? null)) {
                    $report['logowanie_smtp'] = ['wynik' => 'pominieto', 'konto_ustawione' => false, 'wiadomosc_wyslana' => false,
                        'powod' => 'Nie ustawiono loginu ani hasła SMTP. Połączenie anonimowe nie potwierdza uprawnień do wysyłania poczty.'];
                } else {
                    $transport = app(SmtpTransportFactory::class)->create($smtp);
                    // Establishes TLS and AUTH only. No MAIL FROM, RCPT TO or DATA commands are sent.
                    $transport->start();
                    // A server without AUTH can accept a connection even when credentials are set.
                    // Read only the fixed success reply; never export the debug transcript.
                    $authenticated = preg_match('/(?:^|\n)[^\n]*<\s*235[ -]/', $transport->getStream()->getDebug()) === 1;
                    $report['logowanie_smtp'] = ['wynik' => $authenticated ? 'poprawny' : 'pominieto', 'konto_ustawione' => true, 'wiadomosc_wyslana' => false];
                    if (! $authenticated) {
                        $report['logowanie_smtp']['powod'] = 'Serwer nie potwierdził logowania SMTP AUTH. Samo połączenie nie potwierdza uprawnień do wysyłania poczty.';
                        $report['ostrzezenia'][] = $report['logowanie_smtp']['powod'];
                    }
                }
            } catch (Throwable $e) {
                $report['logowanie_smtp'] = ['wynik' => 'blad', ...MailDeliveryFailure::describe($e)];
                $report['ostrzezenia'][] = $report['logowanie_smtp']['reason'];
            } finally {
                $transport?->stop();
            }
        }
        $report['ostrzezenia'] = array_values(array_unique($report['ostrzezenia']));
        return app(RedactSensitiveData::class)->clean($report);
    }

    public function export(bool $checkTls = false, bool $includeLogs = true, bool $checkAuthentication = false): string
    {
        $text = json_encode($this->report($checkTls, $checkAuthentication), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
        if (! $includeLogs) {
            return $text;
        }
        $paths = [];
        foreach (array_unique([config('logging.default'), ...config('logging.channels.stack.channels', [])]) as $name) {
            $config = config('logging.channels.'.$name, []);
            if (($config['driver'] ?? null) === 'daily') {
                $path = $config['path'];
                $extension = pathinfo($path, PATHINFO_EXTENSION);
                $paths = [...$paths, ...(glob(substr($path, 0, -strlen($extension) - 1).'-*.'.$extension) ?: [])];
            } elseif (($config['driver'] ?? null) === 'single') {
                $paths[] = $config['path'];
            }
        }
        $paths = array_filter(array_unique($paths), 'is_readable');
        usort($paths, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        if ($paths) {
            $path = $paths[0];
            $limit = max(1, config('diagnostics.export_lines'));
            $bytes = max(1, config('diagnostics.export_bytes'));
            $handle = fopen($path, 'rb');
            $offset = max(0, filesize($path) - $bytes);
            fseek($handle, $offset);
            if ($offset > 0) {
                fgets($handle);
            }
            $lines = array_slice(explode("\n", stream_get_contents($handle, $bytes)), -$limit);
            fclose($handle);
            $text .= PHP_EOL.'Ostatnie wpisy dziennika aplikacji (dane poufne ukryte):'.PHP_EOL;
            foreach ($lines as $line) {
                $decoded = json_decode($line, true);
                $text .= is_array($decoded) ? json_encode(app(RedactSensitiveData::class)->clean($decoded), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL : app(RedactSensitiveData::class)->text($line).PHP_EOL;
            }
        }
        return $text;
    }
}
