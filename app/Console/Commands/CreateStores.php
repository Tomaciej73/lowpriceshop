<?php

namespace App\Console\Commands;

use App\Models\Store;
use Database\Seeders\StoreSeeder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use function Laravel\Prompts\multiselect;

class CreateStores extends Command implements PromptsForMissingInput
{
    const COMMAND = 'cenowiec:create-stores';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {country : Kraj, dla którego utworzyć sklepy; "all" oznacza wszystkie kraje}'.
        ' {--update : Zaktualizuj istniejący sklep z tym samym identyfikatorem}';

    /**
     * The console command description.
     */
    protected $description = 'Utwórz sklepy';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $country = $this->argument('country');
        $countries = $country === 'all' ? StoreSeeder::getAllCountries() : $country;

        foreach (Arr::wrap($countries) as $country) {
            $stores = StoreSeeder::getStoreData($country);
            foreach ($stores as $storeData) {
                $slug = $storeData['slug'] ?? Str::slug($storeData['name']);

                if ($store = Store::where('slug', $slug)->first()) {
                    if ($this->option('update')) {
                        $this->components->task('Aktualizacja - '.$storeData['name'], fn () => $store->update($storeData));
                    } else {
                        $this->info('Pomijam - '.$storeData['name']);
                    }
                } else {
                    $this->components->task('Tworzenie - '.$storeData['name'], fn () => Store::factory()->createOne($storeData));
                }
            }

        }

        return self::SUCCESS;
    }

    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'country' => fn () => multiselect(
                label: 'Dla którego kraju chcesz utworzyć sklepy?',
                options: StoreSeeder::getAllCountries(),
            ),
        ];
    }
}
