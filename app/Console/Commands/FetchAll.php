<?php

namespace App\Console\Commands;

use App\Services\PriceFetcherService;
use Illuminate\Console\Command;

class FetchAll extends Command
{
    const COMMAND = 'cenowiec:fetch-all';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {--log : Zapisuj przebieg pobierania cen w logach}';

    /**
     * The console command description.
     */
    protected $description = 'Pobierz wszystkie ceny';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        PriceFetcherService::new()
            ->setLogging((bool) $this->option('log'))
            ->updateAllPrices();

        return self::SUCCESS;
    }
}
