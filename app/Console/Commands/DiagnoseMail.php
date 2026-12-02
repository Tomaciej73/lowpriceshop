<?php

namespace App\Console\Commands;

use App\Services\Diagnostics\MailDiagnostics;
use Illuminate\Console\Command;

class DiagnoseMail extends Command
{
    protected $signature = 'cenowiec:diagnose-mail {--tls : Sprawdź połączenie TLS bez wysyłania maila} {--auth : Sprawdź logowanie SMTP bez wysyłania maila} {--logs : Dołącz ostatnie zanonimizowane wpisy dziennika}';

    protected $description = 'Sprawdź pocztę, kolejkę i logi oraz przygotuj raport bez haseł i kodów';

    public function handle(MailDiagnostics $diagnostics): int
    {
        $this->output->write($diagnostics->export((bool) $this->option('tls'), (bool) $this->option('logs'), (bool) $this->option('auth')));
        return self::SUCCESS;
    }
}
