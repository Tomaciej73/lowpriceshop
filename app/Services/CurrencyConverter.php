<?php

namespace App\Services;

use App\Dto\OfferPriceDisplay;
use App\Enums\ExchangeRateProvider;
use App\Exceptions\ExchangeRateException;
use App\Jobs\SyncMissingExchangeRate;
use App\Models\ExchangeRate;
use App\Models\Price;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\ExchangeRates\FrankfurterGlobalRateSource;
use App\Services\ExchangeRates\FrankfurterRateSource;
use App\Services\ExchangeRates\NbpRateSource;
use App\Services\ExchangeRates\RateSource;
use App\Services\ExchangeRates\YahooFinanceRateSource;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\SettingsHelper;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Symfony\Component\Intl\Currencies;

/**
 * Converts store prices into the default currency.
 *
 * Stored prices are never changed: they stay in the store's own currency, and
 * conversion is applied when price history and caches are built. Turning the
 * feature off therefore restores the original behaviour after a cache rebuild.
 *
 * Remote providers store one rate per day in `exchange_rates`. A price is
 * converted with the rate for its own date, falling back to the closest earlier
 * rate (weekends and holidays have none), or the earliest rate for older prices.
 */
class CurrencyConverter
{
    public const string SETTINGS_KEY = 'currency_conversion';

    /**
     * Rate series loaded from the database, keyed "source:BASE:QUOTE".
     *
     * @var array<string, array{dates: array<int, string>, rates: array<int, float>}>
     */
    protected array $series = [];

    /**
     * The settings this converter read, kept until flush(). A setting read runs a
     * database query, and conversion reads the settings for every price.
     *
     * @var array{conversion: array<mixed>, currency: string, locale: string}|null
     */
    protected ?array $settings = null;

    public static function new(): self
    {
        return app(self::class);
    }

    /***************************************************
     * Settings.
     **************************************************/

    /**
     * @return array{conversion: array<mixed>, currency: string, locale: string}
     */
    protected function settings(): array
    {
        return $this->settings ??= [
            'conversion' => (array) SettingsHelper::getSetting(self::SETTINGS_KEY, []),
            'currency' => CurrencyHelper::getCurrency(),
            'locale' => CurrencyHelper::getLocale(),
        ];
    }

    public function isEnabled(): bool
    {
        return (bool) data_get($this->settings()['conversion'], 'enabled', false);
    }

    public function needsRates(): bool
    {
        return $this->isEnabled() || User::query()->whereNotNull('primary_currency')->exists()
            || Product::query()->whereNotNull('notify_price_currency')->orWhereNotNull('price_range_currency')->exists();
    }

    public function provider(): ExchangeRateProvider
    {
        return ExchangeRateProvider::fromSetting(data_get($this->settings()['conversion'], 'provider'));
    }

    /**
     * The currency every price is converted into: the app's default currency.
     */
    public function targetCurrency(): string
    {
        return strtoupper($this->settings()['currency']);
    }

    public function targetLocale(): string
    {
        return $this->settings()['locale'];
    }

    /**
     * Manual rates from settings, keyed by currency: units of the default currency per 1 unit.
     *
     * @return array<string, float>
     */
    public function manualRates(): array
    {
        // A rate entered for another default currency is in the wrong unit: ignore it
        // until it is entered again.
        return self::normalizeManualRates(
            $this->manualRateRows()
                ->reject(fn (array $row): bool => $this->isStaleManualRate($row))
                ->all()
        );
    }

    /**
     * Manual rates that were entered for another default currency and are not used,
     * keyed by currency: the default currency each was entered for.
     *
     * @return array<string, string>
     */
    public function staleManualRates(): array
    {
        return $this->manualRateRows()
            ->filter(fn (array $row): bool => filled($row['currency'] ?? null) && $this->isStaleManualRate($row))
            ->mapWithKeys(fn (array $row): array => [strtoupper((string) $row['currency']) => strtoupper((string) $row['entered_for'])])
            ->sortKeys()
            ->all();
    }

    /**
     * @return Collection<int|string, array<mixed>>
     */
    protected function manualRateRows(): Collection
    {
        /** @var array<int|string, array<mixed>> $rows */
        $rows = array_filter((array) data_get($this->settings()['conversion'], 'manual_rates', []), is_array(...));

        return collect($rows);
    }

    /**
     * Each manual rate records the default currency it was entered for (entered_for).
     *
     * @param  array<string, mixed>  $row
     */
    protected function isStaleManualRate(array $row): bool
    {
        return filled($row['entered_for'] ?? null)
            && strtoupper((string) $row['entered_for']) !== $this->targetCurrency();
    }

    /**
     * Manual rate rows as currency => rate, ignoring incomplete rows and rates of 0 or less.
     *
     * @return array<string, float>
     */
    public static function normalizeManualRates(mixed $rows): array
    {
        $rates = collect(is_array($rows) ? $rows : [])
            ->filter(fn ($row): bool => is_array($row)
                && filled($row['currency'] ?? null)
                && is_numeric($row['rate'] ?? null)
                && (float) $row['rate'] > 0)
            ->mapWithKeys(fn (array $row): array => [strtoupper((string) $row['currency']) => (float) $row['rate']])
            ->all();

        ksort($rates);

        return $rates;
    }

    /**
     * Whether prices in this currency should be (and can be) converted.
     */
    public function shouldConvert(?string $currency): bool
    {
        return $this->isEnabled()
            && filled($currency)
            && strtoupper((string) $currency) !== $this->targetCurrency()
            && $this->rate((string) $currency) !== null;
    }

    /***************************************************
     * Conversion.
     **************************************************/

    /**
     * Units of the default currency one unit of $from buys on $date. Null when no rate is known.
     */
    public function rate(string $from, CarbonInterface|string|null $date = null): ?float
    {
        $from = strtoupper($from);
        $to = $this->targetCurrency();

        if ($from === $to) {
            return 1.0;
        }

        $provider = $this->provider();

        if (! $provider->isRemote()) {
            return $this->manualRates()[$from] ?? null;
        }

        $series = $this->loadSeries($provider, $from, $to);

        if ($series['dates'] === []) {
            return null;
        }

        $day = $date === null ? now()->toDateString() : Carbon::parse($date)->toDateString();

        return $series['rates'][$this->closestIndex($series['dates'], $day)];
    }

    /**
     * Convert an amount into the default currency. Null when no rate is known.
     */
    public function convert(float $amount, string $from, CarbonInterface|string|null $date = null): ?float
    {
        $rate = $this->rate($from, $date);

        return $rate === null ? null : round($amount * $rate, 2);
    }

    /**
     * Convert a history keyed Y-m-d, using each day's own rate. Returned unchanged
     * when conversion is off, not needed, or no rate is known.
     *
     * @param  Collection<string, float|int|string>  $history
     * @return Collection<string, float|int|string>
     */
    public function convertHistory(Collection $history, ?string $from): Collection
    {
        if (! $this->shouldConvert($from)) {
            return $history;
        }

        return $history->map(fn ($value, $date) => $this->convert((float) $value, (string) $from, (string) $date) ?? $value);
    }

    /**
     * A price's value (or unit price) in the default currency, using the currency of
     * the store the price was recorded at. Its own value when it is not converted.
     */
    public function convertPrice(Price $price, string $column = 'price'): float
    {
        // A price saved without a unit price is its own unit price.
        $value = (float) ($column === 'unit_price' ? ($price->unit_price ?? $price->price) : $price->price);

        if (! $this->isEnabled() || ! $price->store_id) {
            return $value;
        }

        $currency = $price->store?->currency;

        if (! $this->shouldConvert($currency)) {
            return $value;
        }

        return $this->convert($value, (string) $currency, $price->created_at) ?? $value;
    }

    /**
     * Currency of each store, keyed by store id.
     *
     * @param  iterable<int|string|null>  $storeIds
     * @return Collection<int, string>
     */
    public function storeCurrencies(iterable $storeIds): Collection
    {
        $ids = collect($storeIds)->filter()->unique()->values();

        return $ids->isEmpty()
            ? collect()
            : Store::query()
                ->whereIn('id', $ids)
                ->get()
                ->mapWithKeys(fn (Store $store): array => [$store->getKey() => (string) $store->currency]);
    }

    /**
     * Format both currencies, with the original first when displaying an offer.
     */
    public function formatWithOriginal(
        float $amount,
        ?string $currency,
        ?string $locale = null,
        CarbonInterface|string|null $date = null,
        bool $originalFirst = false,
    ): string {
        return $this->offerPrice($amount, $currency, $locale, $date, originalFirst: $originalFirst)->text();
    }

    public function offerPrice(
        float $amount,
        ?string $currency,
        ?string $locale = null,
        CarbonInterface|string|null $date = null,
        ?User $viewer = null,
        bool $originalFirst = true,
    ): OfferPriceDisplay {
        if ($preferred = $this->formatForAccount($viewer, $amount, $currency, $locale, $date)) {
            return $preferred;
        }

        $original = CurrencyHelper::toString($amount, locale: $locale, iso: $currency);
        $equivalent = $this->formatEquivalent($amount, $currency, $date);

        if ($equivalent === null) {
            return new OfferPriceDisplay($original);
        }

        return $originalFirst
            ? new OfferPriceDisplay($original, $equivalent)
            : new OfferPriceDisplay($equivalent, $original);
    }

    public function formatForAccount(
        ?User $viewer,
        float $amount,
        ?string $currency,
        ?string $locale = null,
        CarbonInterface|string|null $date = null,
        ?int $precision = null,
    ): ?OfferPriceDisplay {
        if ($viewer?->primary_currency === null) {
            return null;
        }

        $source = strtoupper($currency ?? $this->targetCurrency());
        $primaryCurrency = $viewer->primary_currency;
        $secondaryCurrency = $viewer->secondary_currency;
        $primaryAmount = $this->convertBetween($amount, $source, $primaryCurrency, $date);
        $original = $this->formatCurrency($amount, $source, $locale, $precision);
        $secondaryAmount = $secondaryCurrency === null || $secondaryCurrency === $primaryCurrency
            ? null
            : $this->convertBetween($amount, $source, $secondaryCurrency, $date);

        $format = fn (float $value, string $iso): string => $this->formatCurrency($value, $iso, $viewer->preferredLocale(), $precision);
        if ($primaryAmount === null) {
            $hint = __('No exchange rate for :from to :to', ['from' => $source, 'to' => $primaryCurrency]);
            if ($secondaryAmount !== null && $secondaryCurrency !== $source) {
                return new OfferPriceDisplay($format($secondaryAmount, $secondaryCurrency), hint: $hint.' · '.__('The store price is :price', ['price' => $original]), currency: $secondaryCurrency);
            }

            return new OfferPriceDisplay($original, hint: $hint, currency: $source);
        }

        return new OfferPriceDisplay(
            $format($primaryAmount, $primaryCurrency),
            $secondaryAmount === null ? null : $format($secondaryAmount, $secondaryCurrency),
            $primaryCurrency !== $source && ($secondaryAmount === null || $secondaryCurrency !== $source)
                ? __('The store price is :price', ['price' => $original])
                : null,
            $primaryCurrency,
        );
    }

    /** Format a monetary amount whose currency is already known, such as a statistic. */
    public function formatAmount(float $amount, ?string $currency, ?User $viewer = null, ?string $locale = null, CarbonInterface|string|null $date = null, ?int $precision = null): string
    {
        return $this->formatForAccount($viewer, $amount, $currency, $locale, $date, $precision)?->text()
            ?? $this->formatCurrency($amount, $currency ?? $this->targetCurrency(), $locale, $precision);
    }

    public function targetPriceDisplay(float $amount, string $currency, ?User $viewer = null, CarbonInterface|string|null $date = null): OfferPriceDisplay
    {
        $locale = $viewer?->preferredLocale();
        $precision = strlen(Str::after(rtrim(number_format($amount, 6, '.', ''), '0'), '.'));
        $saved = $this->formatCurrency($amount, $currency, $locale, $precision);
        $preferredCurrency = $viewer?->primary_currency;

        if ($preferredCurrency === null || $preferredCurrency === $currency) {
            return new OfferPriceDisplay($saved, currency: $currency);
        }

        $equivalent = $this->convertBetween($amount, $currency, $preferredCurrency, $date);

        return $equivalent === null
            ? new OfferPriceDisplay($saved, currency: $currency)
            : new OfferPriceDisplay(
                '≈ '.$this->formatCurrency($equivalent, $preferredCurrency, $locale, null),
                __('saved as :price', ['price' => $saved]),
                currency: $preferredCurrency,
            );
    }

    private function formatCurrency(float $amount, string $currency, ?string $locale, ?int $precision): string
    {
        return Number::currency($amount, in: $currency, locale: $locale ?? $this->targetLocale(), precision: max($precision ?? 0, Currencies::getFractionDigits($currency)));
    }

    /** Convert between two currencies using their rates on the same price date. */
    public function convertBetween(float $amount, string $source, string $destination, CarbonInterface|string|null $date = null): ?float
    {
        if ($source === $destination) {
            return $amount;
        }

        $sourceRate = $this->rate($source, $date);
        $destinationRate = $this->rate($destination, $date);

        return $sourceRate !== null && $destinationRate > 0
            ? $amount * $sourceRate / $destinationRate
            : null;
    }

    /** Choose a single currency for a chart, form or comparison. */
    public function comparisonCurrency(?User $viewer, iterable $sources): ?string
    {
        $currencies = collect($sources)->filter()->unique()->values();
        foreach (array_filter([$viewer?->primary_currency, $viewer?->secondary_currency]) as $candidate) {
            if ($currencies->every(fn (string $iso): bool => $this->convertBetween(1, $iso, $candidate) !== null)) {
                return $candidate;
            }
        }

        return $currencies->count() === 1 ? $currencies->first() : null;
    }

    public function formatEquivalent(float $amount, ?string $currency, CarbonInterface|string|null $date = null): ?string
    {
        if (! $this->shouldConvert($currency)) {
            return null;
        }

        $converted = $this->convert($amount, (string) $currency, $date);

        return $converted === null ? null : CurrencyHelper::toString($converted, locale: $this->targetLocale(), iso: $this->targetCurrency());
    }

    /**
     * Forget rates loaded from the database, e.g. after new ones were stored.
     */
    public function flush(): void
    {
        $this->series = [];
        $this->settings = null;
    }

    /***************************************************
     * Fetching rates.
     **************************************************/

    /**
     * Currencies needed for stores, observed offers and account preferences.
     *
     * Stores without URLs are included, so the rates are ready when the first URL is added.
     *
     * @return array<int, string>
     */
    public function neededCurrencies(): array
    {
        return $this->storesByCurrencyInUse()->keys()->all();
    }

    /** Queue missing data outside the request that saves preferences or displays a result. */
    public function requestMissingRates(iterable $currencies): void
    {
        $provider = $this->provider();
        if (! $provider->isRemote() || ! $this->needsRates()) {
            return;
        }

        $base = $this->targetCurrency();
        foreach (collect($currencies)->filter()->unique() as $currency) {
            if (! Currencies::exists($currency) || $this->rate($currency) !== null) {
                continue;
            }
            $last = Cache::get($this->syncStatusKey($provider, $currency, $base).':checked_at');
            if ($last === null || Carbon::parse($last)->lte(now()->subSeconds((int) config('exchange_rates.missing_rate_retry_seconds')))) {
                SyncMissingExchangeRate::dispatch($currency, $base, $provider)->afterCommit();
            }
        }
    }

    /** Currencies with offers can need rates before they have a registered store. */
    protected function storesByCurrencyInUse(): Collection
    {
        $target = $this->targetCurrency();

        $stores = Store::query()
            ->get()
            ->filter(fn (Store $store): bool => filled($store->currency) && strtoupper($store->currency) !== $target)
            ->groupBy(fn (Store $store): string => strtoupper($store->currency));

        $searchCurrencies = UrlResearch::query()
            ->whereNotNull('verified_at')
            ->where('price', '>', 0)
            ->whereNotNull('price_currency')
            ->distinct()
            ->pluck('price_currency');

        $pendingCurrencies = Url::query()
            ->whereNull('store_id')
            ->whereNotNull('pending_offer_quote')
            ->select('pending_offer_quote->currency as currency')
            ->distinct()
            ->toBase()
            ->pluck('currency');

        $primaryCurrencies = User::query()->whereNotNull('primary_currency')->distinct()->pluck('primary_currency');
        $secondaryCurrencies = User::query()->whereNotNull('secondary_currency')->distinct()->pluck('secondary_currency');
        $targetCurrencies = Product::query()->whereNotNull('notify_price_currency')->distinct()->pluck('notify_price_currency');
        $rangeCurrencies = Product::query()->whereNotNull('price_range_currency')->distinct()->pluck('price_range_currency');

        $currencies = $searchCurrencies->concat($pendingCurrencies)
            ->concat($primaryCurrencies)->concat($secondaryCurrencies)->concat($targetCurrencies)->concat($rangeCurrencies)
            ->map(fn (?string $currency): string => strtoupper((string) $currency))
            ->filter(fn (string $currency): bool => $currency !== $target && Currencies::exists($currency))
            ->unique();

        return $stores->union($currencies->mapWithKeys(fn (string $currency): array => [$currency => collect()]))
            ->sortKeys();
    }

    /**
     * Download and store any missing daily rates for every needed currency, back to
     * the oldest price in the price history window (one year).
     *
     * @return array<string, array{added: int, changed: int, error: ?string}> keyed by currency
     */
    public function syncRates(?CarbonInterface $today = null, ?array $onlyCurrencies = null): array
    {
        // Read the settings as saved now.
        $this->settings = null;
        $provider = $this->provider();

        if (! $provider->isRemote() || ! $this->needsRates()) {
            return [];
        }

        $today = ($today ?? now())->copy()->startOfDay();
        $target = $this->targetCurrency();
        $earliest = $this->earliestPriceDate($today);
        $source = $this->rateSource($provider);
        $results = [];

        $currencies = $this->neededCurrencies();
        foreach ($onlyCurrencies === null ? $currencies : array_intersect($currencies, $onlyCurrencies) as $currency) {
            $stored = ExchangeRate::query()
                ->where('source', $provider->value)
                ->where('base_currency', $currency)
                ->where('quote_currency', $target);

            $first = $stored->clone()->min('date');
            $last = $stored->clone()->max('date');

            // Rates are needed back to the oldest price. Start a week before it so the
            // series begins on a published day even when that price is on a weekend or
            // holiday, otherwise the gap would be requested again on every run. Once the
            // series reaches back far enough, only refetch from the last stored day,
            // since a rate for today can still change.
            $start = $first === null || $last === null || Carbon::parse($first)->gt($earliest)
                ? $earliest->copy()->subWeek()
                : Carbon::parse($last);

            try {
                $rates = $source->fetch($currency, $target, $start, $today);
                if ($rates === [] && $last === null) {
                    throw new ExchangeRateException(__('No exchange rate for :from to :to', ['from' => $currency, 'to' => $target]));
                }
                $results[$currency] = [...$this->storeRates($provider, $currency, $target, $rates), 'error' => null];
            } catch (ExchangeRateException $e) {
                Log::warning('Nie udało się pobrać kursów walut', ['currency' => $currency, 'error' => $e->getMessage()]);
                $results[$currency] = ['added' => 0, 'changed' => 0, 'error' => $e->getMessage()];
            }
            Cache::forever($this->syncStatusKey($provider, $currency, $target), [
                'checked_at' => now()->toIso8601String(),
                'error' => $results[$currency]['error'],
            ]);
        }

        $this->flush();

        return $results;
    }

    /**
     * Per needed currency: the rate in use today and where it comes from, for the settings page.
     *
     * @return array<int, array{currency: string, rate: ?float, date: ?string, days: int, store_names: array, checked_at: ?string, fetch_error: ?string}>
     */
    public function status(): array
    {
        $provider = $this->provider();
        $target = $this->targetCurrency();

        return $this->storesByCurrencyInUse()
            ->map(function (Collection $stores, string $currency) use ($provider, $target): array {
                $storeNames = $stores->pluck('name')->filter()->unique()->sort()->values()->all();
                if (! $provider->isRemote()) {
                    return ['currency' => $currency, 'rate' => $this->manualRates()[$currency] ?? null, 'date' => null, 'days' => 0,
                        'store_names' => $storeNames, 'checked_at' => null, 'fetch_error' => null];
                }

                $series = $this->loadSeries($provider, $currency, $target);
                $count = count($series['dates']);
                $lastSync = Cache::get($this->syncStatusKey($provider, $currency, $target), []);

                return [
                    'currency' => $currency,
                    'rate' => $count > 0 ? $series['rates'][$count - 1] : null,
                    'date' => $count > 0 ? $series['dates'][$count - 1] : null,
                    'days' => $count,
                    'store_names' => $storeNames,
                    'checked_at' => $lastSync['checked_at'] ?? null,
                    'fetch_error' => $lastSync['error'] ?? null,
                ];
            })
            ->values()->all();
    }

    protected function syncStatusKey(ExchangeRateProvider $provider, string $base, string $quote): string
    {
        return 'exchange-rates:checked:'.$provider->value.':'.$base.':'.$quote;
    }

    protected function rateSource(ExchangeRateProvider $provider): RateSource
    {
        return match ($provider) {
            ExchangeRateProvider::FrankfurterGlobal => app(FrankfurterGlobalRateSource::class),
            ExchangeRateProvider::Nbp => app(NbpRateSource::class),
            ExchangeRateProvider::Yahoo => app(YahooFinanceRateSource::class),
            default => app(FrankfurterRateSource::class),
        };
    }

    /**
     * Oldest date in the price history window that has a price, at most a year back.
     */
    protected function earliestPriceDate(CarbonInterface $today): Carbon
    {
        $windowStart = Carbon::instance($today)->subYear();
        $oldest = Price::query()->where('created_at', '>=', $windowStart)->min('created_at');

        return $oldest === null ? Carbon::instance($today) : Carbon::parse($oldest)->startOfDay();
    }

    /**
     * Whether a sync stored anything that changes converted prices.
     *
     * @param  array<string, array{added: int, changed: int, error: ?string}>  $results
     */
    public static function ratesChanged(array $results): bool
    {
        return collect($results)->contains(fn (array $result): bool => $result['added'] > 0 || $result['changed'] > 0);
    }

    /**
     * Store fetched rates. Returns how many days are new and how many existing days
     * got a different rate.
     *
     * @param  array<string, float>  $rates
     * @return array{added: int, changed: int}
     */
    protected function storeRates(ExchangeRateProvider $provider, string $base, string $quote, array $rates): array
    {
        if ($rates === []) {
            return ['added' => 0, 'changed' => 0];
        }

        $existing = ExchangeRate::query()
            ->where('source', $provider->value)
            ->where('base_currency', $base)
            ->where('quote_currency', $quote)
            ->whereIn('date', array_keys($rates))
            ->toBase()
            ->get(['date', 'rate'])
            ->mapWithKeys(fn ($row): array => [Carbon::parse($row->date)->toDateString() => (float) $row->rate]);

        $changed = collect($rates)
            // Compare at the 10 decimal places the rate column stores.
            ->filter(fn (float $rate, string $date): bool => $existing->has($date) && round($existing->get($date), 10) !== round($rate, 10))
            ->count();

        $now = now();

        ExchangeRate::query()->upsert(
            collect($rates)->map(fn (float $rate, string $date): array => [
                'source' => $provider->value,
                'base_currency' => $base,
                'quote_currency' => $quote,
                'date' => $date,
                'rate' => $rate,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all(),
            ['source', 'base_currency', 'quote_currency', 'date'],
            ['rate', 'updated_at'],
        );

        return ['added' => count($rates) - $existing->count(), 'changed' => $changed];
    }

    /**
     * @return array{dates: array<int, string>, rates: array<int, float>}
     */
    protected function loadSeries(ExchangeRateProvider $provider, string $base, string $quote): array
    {
        $key = "{$provider->value}:{$base}:{$quote}";

        if (! isset($this->series[$key])) {
            $rows = ExchangeRate::query()
                ->where('source', $provider->value)
                ->where('base_currency', $base)
                ->where('quote_currency', $quote)
                ->orderBy('date')
                ->toBase()
                ->get(['date', 'rate']);

            $this->series[$key] = [
                'dates' => $rows->map(fn ($row): string => Carbon::parse($row->date)->toDateString())->all(),
                'rates' => $rows->map(fn ($row): float => (float) $row->rate)->all(),
            ];
        }

        return $this->series[$key];
    }

    /**
     * Index of the last date on or before $day, or 0 when $day is before every date.
     *
     * @param  array<int, string>  $dates  sorted Y-m-d
     */
    protected function closestIndex(array $dates, string $day): int
    {
        $low = 0;
        $high = count($dates) - 1;
        $found = 0;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);

            if ($dates[$mid] <= $day) {
                $found = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $found;
    }
}
