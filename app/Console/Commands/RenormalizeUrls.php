<?php

namespace App\Console\Commands;

use App\Models\Url;
use Illuminate\Console\Command;

class RenormalizeUrls extends Command
{
    const COMMAND = 'urls:renormalize';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND;

    /**
     * The console command description.
     */
    protected $description = 'Przelicz znormalizowane klucze dopasowania wszystkich obserwowanych adresów URL';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $changed = Url::renormalizeAll();

        $this->components->info(sprintf('Przeliczono %d adresów URL.', $changed));

        return self::SUCCESS;
    }
}
