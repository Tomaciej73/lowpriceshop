<?php

namespace App\Dto;

use App\Models\Product;
use App\Models\User;
use App\Services\CurrencyConverter;
use App\Services\Insights\DailyBestSeriesBuilder;
use App\Services\Insights\ListingHistoriesBuilder;
use App\Services\Insights\ProductInsights;
use Carbon\CarbonInterface;

/**
 * View data for the Overview tab of the product page: the verdict panel and
 * the "Where to buy" table.
 *
 * @phpstan-type ListingRow array{
 *     store: ?string,
 *     pack: ?string,
 *     unitPrice: string,
 *     packPrice: ?string,
 *     hasVisiblePrice: bool,
 *     delta30: ?string,
 *     delta30Tone: string,
 *     sparkline: ?string,
 *     checkedAgo: ?string,
 *     stale: bool,
 *     url: ?string,
 *     urlId: ?int,
 *     currency: string,
 *     cache: PriceCacheDto,
 * }
 */
class ProductPageDto
{
    /**
     * @param  ?array{price: float, store: ?string, date: string}  $lowestEver
     * @param  ?array{price: string, note: string, position: ?float, reached: bool}  $target
     * @param  list<ListingRow>  $inStock
     * @param  list<ListingRow>  $outOfStock
     */
    public function __construct(
        public readonly ProductCardDto $card,
        public readonly string $headline,
        public readonly ?array $lowestEver,
        public readonly ?string $lowestEverPrice,
        public readonly ?array $target,
        public readonly array $inStock,
        public readonly array $outOfStock,
        public readonly bool $lowestIsUnusual = false,
        public readonly bool $mixedCurrencies = false,
        public readonly ?string $verdictCurrency = null,
    ) {}

    /**
     * Whether a row shows its currency code: when the listings are not ranked,
     * or when the row is in another currency than the verdict.
     *
     * @param  ListingRow  $row
     */
    public function showsCurrency(array $row): bool
    {
        return $this->mixedCurrencies || ($this->verdictCurrency !== null && $row['currency'] !== $this->verdictCurrency);
    }

    public static function fromProduct(Product $product, ?User $viewer = null): self
    {
        $card = ProductCardDto::fromProduct($product, $viewer);
        $prices = $product->getPriceCache();
        $insights = ProductInsights::for($product);
        $latest = $card->latestPrice;
        $converter = CurrencyConverter::new();

        $stats = $insights->stats;
        $lowestEver = $card->low && $stats->lowestDate
            ? ['price' => $stats->lowest, 'store' => $stats->lowestStore, 'date' => $stats->lowestDate]
            : null;
        $rows = $prices->map(self::listingRow(...));

        // Without currency conversion, listings in different currencies are not
        // ranked. Out-of-stock listings in another currency do not count.
        $verdictCurrency = PriceCacheDto::verdictCurrency($prices);
        $mixedCurrencies = $prices->isNotEmpty() && $verdictCurrency === null;

        return new self(
            card: $card,
            headline: $latest?->hasVisiblePrice()
                ? self::headline($card->verdictTone, $latest->getStoreName(), $mixedCurrencies)
                : __('Price not confirmed'),
            lowestEver: $lowestEver,
            lowestEverPrice: $lowestEver
                ? $converter->formatAmount($lowestEver['price'], $latest?->getCurrency(), $viewer, $latest?->getLocale(), $lowestEver['date'])
                : null,
            // The marker uses the meter's range, which leaves out unusual days.
            target: self::target($product, $viewer, $card->rangeLow, $card->rangeHigh, $verdictCurrency),
            inStock: $rows->reject(fn (array $row): bool => $row['cache']->isUnavailable())->values()->all(),
            outOfStock: $rows->filter(fn (array $row): bool => $row['cache']->isUnavailable())->values()->all(),
            // The meter leaves out unusual readings. When the lowest one is among them, the tile says so.
            lowestIsUnusual: $lowestEver !== null && $card->outlierCount > 0 && $stats->lowest < $card->rangeLow - 0.005,
            mixedCurrencies: $mixedCurrencies,
            verdictCurrency: $verdictCurrency,
        );
    }

    /**
     * The prices that a target price compares with, for the Alerts tab: the
     * cheapest in-stock pack price today and the 12-month low. Alerts use the
     * price you pay, so both are pack prices. The low leaves out unusual
     * readings, as the price meter does.
     */
    public static function alertPriceContext(Product $product, ?User $viewer = null): ?string
    {
        $prices = $product->getPriceCache();

        if ($prices->isEmpty()) {
            return null;
        }

        $cheapest = $product->cheapestInStockListing();
        $format = $cheapest ?? $prices->first();
        $converter = CurrencyConverter::new();

        $since = now()->subYear()->toDateString();
        $days = (new DailyBestSeriesBuilder)
            ->fromListings((new ListingHistoriesBuilder)->build($product, 'price'), dropOutliers: false)
            ->filter(fn (float $value, string $date): bool => $date >= $since && $value > 0);

        $parts = [];

        if ($cheapest !== null) {
            $parts[] = __('Cheapest in stock today: :price at :store', [
                'price' => $viewer?->primary_currency === null ? $cheapest->getPriceFormatted() : $cheapest->displayPrice($viewer, unit: false)->text(),
                'store' => $cheapest->getStoreName(),
            ]);
        }

        // Without one currency, the daily lows mix amounts in different currencies.
        if ($days->isNotEmpty() && PriceCacheDto::verdictCurrency($prices) !== null) {
            [$low] = ProductCardDto::meterRange($days->values()->all(), $days->min(), $days->max(), $cheapest?->getPrice() ?? 0.0);
            $parts[] = __('12-month low: :price', [
                'price' => $converter->formatAmount($low, $format->getCurrency(), $viewer, $format->getLocale(), $days->search($low) ?: null),
            ]);
        }

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Without a comparison there is no best price, so the headline points to
     * the table instead of naming a store.
     */
    private static function headline(string $verdictTone, ?string $store, bool $mixedCurrencies = false): string
    {
        if ($mixedCurrencies) {
            return __('Compare the stores below');
        }

        return match ($verdictTone) {
            'great', 'good' => __('Buy now at :store', ['store' => $store]),
            'fair' => __('A fair price at :store', ['store' => $store]),
            'pricey', 'wait' => __('Consider waiting'),
            default => __('Best price at :store', ['store' => $store]),
        };
    }

    /**
     * The alert target. A price alert compares the target with the price the
     * store charges on each in-stock listing, so this uses the lowest of those
     * prices. The meter shows unit prices, so the target marker shows only when
     * that listing is a single item.
     *
     * @return ?array{price: string, note: string, position: ?float, reached: bool}
     */
    private static function target(Product $product, ?User $viewer, float $low, float $high, ?string $verdictCurrency): ?array
    {
        $target = (float) ($product->notify_price ?? 0);

        if ($target <= 0) {
            return null;
        }

        $converter = CurrencyConverter::new();
        $currency = $product->targetPriceCurrency();
        $cheapest = $product->cheapestInStockListing($currency);
        $unconverted = $cheapest === null ? $product->cheapestInStockListing() : null;
        $date = $cheapest?->getLastScrapeDate();
        $current = $cheapest?->priceInCurrency($currency);
        $reached = $current > 0 && $current <= $target;
        $meterTarget = $verdictCurrency === null ? null : $converter->convertBetween($target, $currency, $verdictCurrency, $date);
        $onMeter = $high > 0 && $cheapest !== null && ! $cheapest->hasPriceFactor() && $meterTarget !== null;

        return [
            'price' => $product->formattedTargetPrice($viewer, $date),
            'note' => match (true) {
                $reached && $cheapest->hasPriceFactor() => __('Reached at :store (:price pack)', ['store' => $cheapest->getStoreName(), 'price' => $viewer?->primary_currency === null ? $cheapest->getPriceFormatted() : $cheapest->displayPrice($viewer, unit: false)->text()]),
                $reached => __('Reached at :store', ['store' => $cheapest->getStoreName()]),
                $unconverted !== null => __('No exchange rate for :from to :to', ['from' => $unconverted->getOriginalCurrency() ?? $unconverted->getCurrency(), 'to' => $currency]),
                $current <= 0 => __('No listing in stock'),
                default => __(':amount away', ['amount' => $converter->formatAmount($current - $target, $currency, $viewer, date: $date)]),
            },
            'position' => $onMeter ? ProductCardDto::meterPosition($meterTarget, $low, $high) : null,
            'reached' => $reached,
        ];
    }

    /**
     * @return ListingRow
     */
    private static function listingRow(PriceCacheDto $cache): array
    {
        $history = $cache->getHistory(PHP_INT_MAX);
        $since30 = now()->subDays(30)->toDateString();
        $since90 = now()->subDays(90)->toDateString();
        $price = $cache->getPrice();

        // The price on the last recorded day 30 or more days ago.
        $then = $history->filter(fn ($value, $date): bool => (string) $date <= $since30)->last();
        $delta30 = $then ? ProductCardDto::deltaPercent($price, (float) $then) : null;

        $lastScrape = $cache->getLastCheckDate();
        $packParts = array_filter([
            $cache->getVariant(),
            $cache->hasPriceFactor() ? __(':count :unit', ['count' => $cache->getPriceFactor() + 0, 'unit' => $cache->getUnitOfMeasurePlural()]) : null,
        ]);

        return [
            'store' => $cache->getStoreName(),
            'pack' => $packParts ? implode(' · ', $packParts) : null,
            'unitPrice' => $cache->getUnitPriceFormatted(),
            'packPrice' => $cache->hasPriceFactor() ? $cache->getPriceFormatted() : null,
            'hasVisiblePrice' => $cache->hasVisiblePrice(),
            'delta30' => $delta30,
            'delta30Tone' => $then ? ProductCardDto::priceTone($price, (float) $then) : 'flat',
            'sparkline' => ProductCardDto::sparklinePath(
                $history->filter(fn ($value, $date): bool => (string) $date >= $since90 && (float) $value > 0)->values()->all()
            ),
            'checkedAgo' => $lastScrape?->diffForHumans(syntax: CarbonInterface::DIFF_RELATIVE_TO_NOW, short: true),
            'stale' => ! $cache->isLastScrapeSuccessful() || $cache->isOverdue(),
            'url' => $cache->getUrl(),
            'urlId' => $cache->getUrlId(),
            'currency' => $cache->getCurrency(),
            'cache' => $cache,
        ];
    }
}
