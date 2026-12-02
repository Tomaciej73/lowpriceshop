<?php

namespace App\Console\Commands;

use App\Services\SearchService;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;

use function Laravel\Prompts\text;

class BuildSearchResearch extends Command implements PromptsForMissingInput
{
    const COMMAND = 'cenowiec:build-search-research';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {product_name : The name of the product}';

    /**
     * The console command description.
     */
    protected $description = 'Zbuduj pamięć podręczną wyszukiwania produktu';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $productName = $this->argument('product_name');

        $this->getOutput()->title('Wyszukiwanie: '.$productName);

        $service = SearchService::new($productName)
            ->setUseLaravelLog(true);

        try {
            $service->build($productName);

            $this->getOutput()->success('Zbudowano pamięć podręczną wyszukiwania');
        } catch (Exception $e) {
            $this->getOutput()->error('Nie udało się zbudować pamięci podręcznej wyszukiwania: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'product_name' => fn () => text(
                label: 'Jakiego produktu chcesz szukać?',
            ),
        ];
    }
}
