<?php

namespace App\Console\Commands;

use App\Services\Accounts\AccountMailOutbox;
use Illuminate\Console\Command;

class DeliverAccountMessages extends Command
{
    public const COMMAND = 'cenowiec:deliver-account-mail';

    protected $signature = self::COMMAND;

    protected $description = 'Dostarcz oczekujące wiadomości kont i usuń wygasłe kody';

    public function handle(AccountMailOutbox $outbox): int
    {
        \Illuminate\Support\Facades\Cache::forever('diagnostics:mail-schedule:last_run', now()->toIso8601String());
        $sent = $outbox->processPending();
        if ($sent > 0) {
            $this->components->info('Dostarczone wiadomości kont: '.$sent.'.');
        }

        return self::SUCCESS;
    }
}
