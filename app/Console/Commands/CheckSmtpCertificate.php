<?php

namespace App\Console\Commands;

use App\Services\Mail\SmtpCertificateMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckSmtpCertificate extends Command
{
    public const COMMAND = 'cenowiec:check-smtp-tls';

    protected $signature = self::COMMAND;

    protected $description = 'Sprawdź TLS serwera SMTP i zapisz jego zweryfikowany certyfikat';

    public function handle(SmtpCertificateMonitor $monitor): int
    {
        if (config('mail.default') !== 'smtp') {
            $this->components->info('Poczta SMTP jest wyłączona; pominięto kontrolę certyfikatu.');

            return self::SUCCESS;
        }
        try {
            $result = $monitor->check();
            $message = 'Certyfikat SMTP został zweryfikowany i zapisany. Ważny do '.$result['expires_at'].'.';
            Log::info($message, $result);
            $this->components->info($message);
            if ($result['days_remaining'] <= (int) config('mail.tls_check.warning_days')) {
                $warning = 'Certyfikat SMTP wkrótce wygaśnie. Pozostało dni: '.$result['days_remaining'].'.';
                Log::warning($warning, ['host' => $result['host'], 'expires_at' => $result['expires_at']]);
                $this->components->warn($warning);
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Kontrola certyfikatu SMTP nie powiodła się.', ['reason' => $e->getMessage()]);
            $this->components->error('Kontrola certyfikatu SMTP nie powiodła się: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
