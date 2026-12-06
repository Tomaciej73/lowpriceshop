<?php

namespace App\Jobs;

use App\Enums\ExchangeRateProvider;
use App\Services\CurrencyConverter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncMissingExchangeRate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct(public string $currency, public string $base, public ExchangeRateProvider $provider) {}

    public function uniqueId(): string
    {
        return $this->provider->value.':'.$this->currency.':'.$this->base;
    }

    public function handle(CurrencyConverter $converter): void
    {
        if ($this->provider === $converter->provider() && $this->base === $converter->targetCurrency() && $converter->rate($this->currency) === null) {
            $results = $converter->syncRates(onlyCurrencies: [$this->currency]);
            if ($converter->isEnabled() && CurrencyConverter::ratesChanged($results)) {
                RegeneratePriceCache::dispatch($this->currency);
            }
        }
    }
}
