<?php

namespace App\Console\Commands;

use App\Services\PriceFetcherService;
use Illuminate\Console\Command;

class FetchDue extends Command
{
    const COMMAND = 'cenowiec:fetch-due';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {--log : Zapisuj przebieg pobierania cen w logach}';

    /**
     * The console command description.
     */
    protected $description = 'Pobierz ceny produktów zgodnie z harmonogramem kontroli';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        PriceFetcherService::new()
            ->setLogging((bool) $this->option('log'))
            ->updateDuePrices();

        return self::SUCCESS;
    }
}
