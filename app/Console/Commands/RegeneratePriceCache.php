<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Store;
use App\Services\CurrencyConverter;
use Illuminate\Console\Command;

class RegeneratePriceCache extends Command
{
    const COMMAND = 'cenowiec:regenerate-price-cache';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {--currency= : Waluta oferty lub ceny docelowej}';

    /**
     * The console command description.
     */
    protected $description = 'Przelicz pamięć podręczną cen produktów';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Convert with the settings and rates as saved now.
        CurrencyConverter::new()->flush();

        $products = Product::query();
        if (filled($currency = $this->option('currency'))) {
            $stores = Store::query()->get()->filter(fn (Store $store): bool => $store->currency === $currency)->modelKeys();
            $products->where(fn ($query) => $query
                ->whereHas('urls', fn ($urls) => $urls->whereIn('store_id', $stores))
                ->orWhereHas('prices', fn ($prices) => $prices->whereIn('prices.store_id', $stores))
                ->orWhere('notify_price_currency', $currency));
        }

        $products->eachById(
            fn (Product $product) => $this->components->task(
                '(ID: '.$product->getKey().') '.$product->title_short,
                fn () => tap($product, function (Product $product): void {
                    $product->updatePriceCache();
                    $product->updateInsightsCache();
                })),
        );

        return self::SUCCESS;
    }
}
