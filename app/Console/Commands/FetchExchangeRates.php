<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\CurrencyConverter;
use Illuminate\Console\Command;

class FetchExchangeRates extends Command
{
    const COMMAND = 'cenowiec:fetch-exchange-rates';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {--no-rebuild : Nie przeliczaj pamięci podręcznej cen po pobraniu kursów}';

    /**
     * The console command description.
     */
    protected $description = 'Pobierz kursy walut i przelicz ceny po ich zmianie';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $converter = CurrencyConverter::new();

        if (! $converter->needsRates()) {
            $this->components->info('Przeliczanie walut jest wyłączone.');

            return self::SUCCESS;
        }

        if (! $converter->provider()->isRemote()) {
            $this->components->info('Przeliczanie walut używa kursów ręcznych; nie ma nic do pobrania.');

            return self::SUCCESS;
        }

        $results = $converter->syncRates();

        if ($results === []) {
            $this->components->info('Wszystkie używane waluty są zgodne z walutą bazową '.$converter->targetCurrency().'.');

            return self::SUCCESS;
        }

        $this->table(
            ['Waluta', 'Nowe kursy', 'Zmienione kursy', 'Błąd'],
            collect($results)->map(fn (array $result, string $currency): array => [
                $currency.' → '.$converter->targetCurrency(),
                $result['added'],
                $result['changed'],
                $result['error'] ?? '',
            ])->values()->all()
        );

        if (CurrencyConverter::ratesChanged($results) && ! $this->option('no-rebuild')) {
            if ($converter->isEnabled()) {
                $this->call(RegeneratePriceCache::COMMAND);
            } else {
                Product::query()->where('notify_price', '>', 0)->eachById(fn (Product $product) => $product->updateInsightsCache());
            }
        }

        return collect($results)->every(fn (array $result): bool => $result['error'] !== null)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
