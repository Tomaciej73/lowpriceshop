<?php

namespace App\Console\Commands;

use App\Jobs\DiscoverProductOffersJob;
use App\Models\Product;
use Illuminate\Console\Command;

class DiscoverDueOffers extends Command
{
    public const COMMAND = 'cenowiec:discover-due';
    protected $signature = self::COMMAND;
    protected $description = 'Zleć cykliczne wyszukiwanie nowych ofert monitorowanych produktów';

    public function handle(): int
    {
        if (! config('product_discovery.enabled')) {
            return self::SUCCESS;
        }
        Product::query()->published()->where('paused', false)->where('auto_discovery_enabled', true)
            ->whereHas('user', fn ($query) => $query->whereNotNull('email_verified_at'))
            ->where(fn ($query) => $query->whereNull('next_discovery_at')->orWhere('next_discovery_at', '<=', now()))
            ->orderBy('next_discovery_at')->limit(max(1, (int) config('product_discovery.products_per_tick')))
            ->pluck('id')->each(fn ($id) => DiscoverProductOffersJob::dispatch((int) $id));
        return self::SUCCESS;
    }
}
