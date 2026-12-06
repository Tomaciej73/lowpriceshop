<?php

namespace App\Models;

use App\Dto\PriceCacheDto;
use App\Enums\AvailabilityAlertScope;
use App\Enums\CheckFailureReason;
use App\Enums\Statuses;
use App\Enums\StockStatus;
use App\Enums\Trend;
use App\Events\NotifyPriceChangeEvent;
use App\Filament\Actions\BaseAction;
use App\Services\CurrencyConverter;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\Insights\ProductInsights;
use App\Services\ProductListSegments;
use App\Services\ScrapeUrl;
use App\Services\StockAlertBatch;
use Carbon\Carbon;
use Cron\CronExpression;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property ?string $title
 * @property ?string $title_short
 * @property string $primary_image
 * @property ?string $image
 * @property array $action_urls
 * @property ?string $view_url
 * @property array $price_cache
 * @property string $average_price
 * @property string $trend
 * @property EloquentCollection<Url> $urls
 * @property EloquentCollection<Tag> $tags
 * @property ?float $notify_price
 * @property ?string $notify_price_currency
 * @property ?float $notify_percent
 * @property ?float $ignore_price_below
 * @property ?float $ignore_price_above
 * @property ?string $price_range_currency
 * @property bool $notify_in_stock
 * @property bool $notify_on_change
 * @property ?int $refresh_interval
 * @property ?Carbon $next_check_at
 * @property bool $paused
 * @property ?User $user
 * @property int $user_id
 * @property array $price_aggregates
 * @property array $urls_array
 * @property array $ignored_urls
 * @property array $ignored_search_urls
 * @property float $current_price
 * @property bool $is_last_scrape_successful
 * @property bool $is_notified_price
 * @property ?string $unit_of_measure
 * @property Carbon $created_at
 * @property string $first_scrape_date
 */
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected $guarded = [
        'price',
    ];

    protected $hidden = [
        'insights_cache',
    ];

    protected $casts = [
        'status' => Statuses::class,
        'ignored_urls' => 'array',
        'price_cache' => 'array',
        'insights_cache' => 'array',
        'created_at' => 'datetime',
        'favourite' => 'boolean',
        'notify_in_stock' => 'boolean',
        'notify_on_change' => 'boolean',
        'next_check_at' => 'datetime',
        'refresh_interval' => 'integer',
        'paused' => 'boolean',
        'ignore_price_below' => 'float',
        'ignore_price_above' => 'float',
        'auto_discovery_enabled' => 'boolean',
        'next_discovery_at' => 'datetime',
        'last_discovery_at' => 'datetime',
        'discovery_summary' => 'array',
    ];

    /**
     * The sorted price cache, kept with the raw JSON it came from. A page reads
     * the price cache many times per product, so this stops repeated sorting.
     *
     * @var ?array{raw: mixed, schedule: array<int, mixed>, value: Collection<int, PriceCacheDto>}
     */
    private ?array $priceCacheMemo = null;

    /** The oldest price. A percent alert compares with it on each check. */
    private ?Price $firstPriceMemo = null;

    public static function booted()
    {
        static::deleted(function (Product $product) {
            // Delete all related urls, should cascade to prices.
            $product->urls()->delete();
            ProductListSegments::forget((int) $product->user_id);
        });

        static::saved(function (Product $product): void {
            ProductListSegments::forget((int) $product->user_id);
            if ($product->wasRecentlyCreated || $product->wasChanged(['notify_price_currency', 'price_range_currency'])) {
                $currencies = array_filter([$product->notify_price_currency, $product->price_range_currency]);
                if ($currencies !== []) {
                    CurrencyConverter::new()->requestMissingRates($currencies);
                }
            }
        });

        static::saving(function (Product $product) {
            $product->notify_price_currency = $product->notify_price === null ? null : $product->targetPriceCurrency();
            $product->price_range_currency = $product->ignore_price_below === null && $product->ignore_price_above === null
                ? null : $product->priceRangeCurrency();

            if (! $product->exists) {
                $product->auto_discovery_enabled ??= (bool) config('product_discovery.enabled')
                    && (bool) \App\Services\SearchPreferences::forUser($product->user_id)->get('monitoring_enabled');
            }
            if ($product->auto_discovery_enabled) {
                $product->refresh_interval ??= max((int) config('product_discovery.minimum_interval_seconds'),
                    (int) \App\Services\SearchPreferences::forUser($product->user_id)->get('monitoring_interval'));
                if ($product->isDirty(['auto_discovery_enabled', 'discovery_query', 'title', 'refresh_interval', 'paused', 'status']) || ! $product->next_discovery_at) {
                    $product->next_discovery_at = now();
                    $product->last_discovery_status = null;
                }
            } else {
                $product->next_discovery_at = null;
            }
            // Keep next_check_at in sync with the custom interval. Products without
            // a custom interval follow the global schedule (no next_check_at).
            if (is_null($product->refresh_interval)) {
                $product->next_check_at = null;
            } elseif ($product->isDirty('refresh_interval') || is_null($product->next_check_at)) {
                // Newly given (or changed) a custom interval: make it due on the
                // next run so the new cadence takes effect immediately.
                $product->next_check_at = now();
            }
        });

        static::updated(function (Product $product): void {
            // A changed target price affects the insights target tracker; rebuild
            // the cache out-of-band (queued) so it is correct without a new scrape.
            if ($product->wasChanged(['notify_price', 'notify_price_currency'])) {
                NotifyPriceChangeEvent::dispatch($product);
            }
        });
    }

    /**
     * Push next_check_at out by the custom interval (plus a little jitter to
     * stagger checks and avoid hammering a store). Saved quietly so it doesn't
     * re-trigger the saving hook or model events.
     */
    public function scheduleNextCheck(): void
    {
        if (! $this->refresh_interval) {
            return;
        }

        $jitter = random_int(0, (int) min((int) round($this->refresh_interval / 10), 300));

        $this->forceFill([
            'next_check_at' => now()->addSeconds($this->refresh_interval + $jitter),
        ])->saveQuietly();
    }

    /**
     * Estimated time of the next price check, for the live countdown.
     *
     * Custom-interval products use their stored next_check_at; products on the
     * global schedule derive it from the scrape_schedule cron. Paused products
     * have no upcoming check.
     */
    public function nextCheckEstimate(): ?Carbon
    {
        if ($this->paused) {
            return null;
        }

        if ($this->refresh_interval && $this->next_check_at) {
            return $this->next_check_at;
        }

        return $this->globalScheduleRun('next');
    }

    /**
     * Start of the current check window, used as the progress-bar baseline so
     * the bar fills as the next check approaches. Null when paused.
     */
    public function currentCheckPeriodStart(): ?Carbon
    {
        if ($this->paused) {
            return null;
        }

        if ($this->refresh_interval && $this->next_check_at) {
            return $this->next_check_at->copy()->subSeconds($this->refresh_interval);
        }

        return $this->globalScheduleRun('previous');
    }

    /**
     * Coarse, rounded label for the upcoming check, e.g. "1h", "2d" or "<1h".
     * Null when there is no scheduled check (paused / unscheduled).
     */
    public function nextCheckShortLabel(): ?string
    {
        $next = $this->nextCheckEstimate();

        if (! $next) {
            return null;
        }

        $seconds = $next->getTimestamp() - now()->getTimestamp();

        if ($seconds <= 0) {
            return __('due');
        }

        if ($seconds >= 3600) {
            $hours = (int) round($seconds / 3600);

            // Once the rounded hours reach a full day, show days so we never
            // render "24h" instead of "1d".
            return $hours >= 24
                ? ((int) round($seconds / 86400)).'d'
                : $hours.'h';
        }

        return '<1h';
    }

    public function targetPriceCurrency(): string
    {
        return strtoupper($this->notify_price_currency ?? CurrencyHelper::getCurrency());
    }

    public function formattedTargetPrice(?User $viewer = null): string
    {
        $amount = (float) $this->notify_price;
        $precision = strlen(Str::after(rtrim(number_format($amount, 6, '.', ''), '0'), '.'));

        return CurrencyConverter::new()->formatAmount($amount, $this->targetPriceCurrency(), locale: $viewer?->preferredLocale(), precision: $precision);
    }

    public function priceRangeCurrency(): string
    {
        return strtoupper($this->price_range_currency ?? CurrencyHelper::getCurrency());
    }

    /** The price paid for the pack is compared in the saved range currency. */
    public function priceOutsideRange(float $price, ?string $currency = null): ?CheckFailureReason
    {
        if ($this->ignore_price_below === null && $this->ignore_price_above === null) {
            return null;
        }
        $converter = CurrencyConverter::new();
        $price = $converter->convertBetween($price, $currency ?? $converter->targetCurrency(), $this->priceRangeCurrency());
        if ($price === null) {
            return null;
        }

        if ($this->ignore_price_below !== null && $price < $this->ignore_price_below) {
            return CheckFailureReason::PriceBelowRange;
        }

        if ($this->ignore_price_above !== null && $price > $this->ignore_price_above) {
            return CheckFailureReason::PriceAboveRange;
        }

        return null;
    }

    /**
     * A listing last checked before this time missed a whole scheduled check,
     * so the scheduler may have stopped. Null for products the scheduler does
     * not check: paused or unpublished products.
     *
     * Custom interval: two intervals and one hour ago. Global schedule: one hour
     * before the run before the last run.
     */
    public function checkOverdueBefore(): ?Carbon
    {
        if ($this->paused || $this->status !== Statuses::Published) {
            return null;
        }

        if ($this->refresh_interval) {
            return now()->subSeconds(2 * $this->refresh_interval)->subHour();
        }

        $expression = SettingsHelper::getSetting('scrape_schedule', '0 6 * * *');

        try {
            return Carbon::instance((new CronExpression($expression))->getPreviousRunDate('now', 1))->subHour();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolve the next/previous run of the global scrape_schedule cron.
     */
    protected function globalScheduleRun(string $direction): ?Carbon
    {
        $expression = SettingsHelper::getSetting('scrape_schedule', '0 6 * * *');

        try {
            $cron = new CronExpression($expression);

            return Carbon::instance(
                $direction === 'previous' ? $cron->getPreviousRunDate() : $cron->getNextRunDate()
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /***************************************************
     * Relationships.
     **************************************************/

    /**
     * Product has many urls.
     */
    /** @return HasMany<Url, $this> */
    public function urls(): HasMany
    {
        return $this->hasMany(Url::class)->orderBy('urls.id');
    }

    /** @return HasMany<ProductOfferSearch, $this> */
    public function offerSearches(): HasMany
    {
        return $this->hasMany(ProductOfferSearch::class);
    }

    /**
     * Product has many users.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Product has many prices through urls.
     */
    public function prices(): HasManyThrough
    {
        return $this->hasManyThrough(
            Price::class,
            Url::class,
            'product_id', // Foreign key on the urls table...
            'url_id', // Foreign key on the prices table...
            'id', // Local key on the product table...
            'id' // Local key on the prices table...
        );
    }

    /**
     * Product has many stores through urls.
     */
    public function stores(): HasManyThrough
    {
        return $this->hasManyThrough(
            Store::class,
            Url::class,
            'product_id', // Foreign key on the urls table...
            'id', // Foreign key on the store table...
            'id', // Local key on the product table...
            'store_id' // Local key on the stores table...
        );
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(Tag::class, 'taggable')->using(ProductTag::class);
    }

    /***************************************************
     * Scopes.
     **************************************************/

    /**
     * Scope to only published products.
     */
    public function scopePublished(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where('status', Statuses::Published);
    }

    /**
     * Scope to only favoured products.
     */
    public function scopeFavourite(EloquentBuilder $query, bool $favourite = true): EloquentBuilder
    {
        return $query->where('favourite', $favourite);
    }

    /**
     * Scope to only current user.
     */
    public function scopeCurrentUser(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where('user_id', auth()->id());
    }

    /**
     * Scope the lowest price in days.
     */
    public function scopeLowestPriceInDays(EloquentBuilder $query, int $days = 7): EloquentBuilder
    {
        // Converted prices only exist in the price cache, so compare there rather
        // than against the raw prices table, which mixes currencies.
        if (CurrencyConverter::new()->isEnabled()) {
            return $query->whereKey(self::idsWithLowestPriceInDays($days));
        }

        return $query->whereHas('prices', function ($priceQuery) use ($days) {
            $priceQuery
                ->where('prices.created_at', '>=', Carbon::now()->subDays($days)->startOfDay())
                ->where('prices.created_at', '<', Carbon::now()->startOfDay())
                ->where('prices.price', '>', 0)
                ->whereColumn('current_price', '<', 'prices.price');
        });
    }

    /**
     * Products whose current price is below a price they had in the $days before today,
     * read from the (converted) daily history in the price cache. Mirrors the SQL in
     * scopeLowestPriceInDays().
     *
     * @return array<int, int>
     */
    protected static function idsWithLowestPriceInDays(int $days): array
    {
        $converter = CurrencyConverter::new();

        $prices = DB::table('prices')
            ->join('urls', 'prices.url_id', '=', 'urls.id')
            ->join('products', 'urls.product_id', '=', 'products.id')
            ->where('prices.created_at', '>=', Carbon::now()->subDays($days)->startOfDay())
            ->where('prices.created_at', '<', Carbon::now()->startOfDay())
            ->where('prices.price', '>', 0)
            ->get([
                'prices.price',
                'prices.created_at',
                DB::raw('COALESCE(prices.store_id, urls.store_id) as store_id'),
                'urls.product_id',
                'products.current_price',
            ]);

        $currencies = $converter->storeCurrencies($prices->pluck('store_id'));

        return $prices
            ->filter(function (object $row) use ($converter, $currencies): bool {
                $currency = $currencies->get($row->store_id);
                $price = $converter->shouldConvert($currency)
                    ? ($converter->convert((float) $row->price, (string) $currency, $row->created_at) ?? (float) $row->price)
                    : (float) $row->price;

                return (float) $row->current_price < $price;
            })
            ->pluck('product_id')
            ->unique()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /***************************************************
     * Attributes.
     **************************************************/

    /**
     * Price trend for the cheapest in-stock listing. It compares the current
     * unit price with the daily best unit price statistics, as the cards do.
     */
    public function trend(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if ($this->current_price <= 0) {
                    return Trend::None->value;
                }

                $stats = ProductInsights::for($this)->stats;

                return Trend::calculateTrend($this->current_price, $stats->average, $stats->lowest);
            },
        );
    }

    /**
     * Does the product have a price history.
     */
    public function hasHistory(): Attribute
    {
        return Attribute::make(
            get: function (): bool {
                return $this->trend !== Trend::None->value;
            },
        );
    }

    /**
     * Format price aggregates only when linked stores share one currency.
     */
    public function priceAggregates(): Attribute
    {
        return Attribute::make(get: fn (): Collection => $this->formattedPriceAggregates());
    }

    public function formattedPriceAggregates(?User $viewer = null): Collection
    {
        $priceCache = collect($this->price_cache ?? []);
        if ($priceCache->pluck('currency')->filter()->unique()->count() > 1) {
            return collect();
        }

        $first = $priceCache->first(fn (array $entry): bool => ! empty($entry['currency']));
        $converter = CurrencyConverter::new();

        return collect(['max', 'avg', 'min'])
            ->mapWithKeys(fn (string $method): array => [$method => $this->getPriceCacheAggregate($method)])
            ->filter(fn (float $value): bool => $value > 0)
            ->map(fn (float $value): string => $converter->formatAmount($value, $first['currency'] ?? null, $viewer, $first['locale'] ?? null));
    }

    /**
     * Get main image with fallback.
     */
    public function getPrimaryImageAttribute(): string
    {
        return $this->absoluteImageUrl() ?? asset('/images/placeholder.png');
    }

    /**
     * The product image as a full URL, or null when the product has no image.
     *
     * A store can save a relative path, such as a local image proxy. A relative
     * path does not load in an email or a chat message, so it gets the app URL.
     * A protocol-relative URL ("//cdn…") stays as it is.
     */
    public function absoluteImageUrl(): ?string
    {
        $image = $this->cleanImage();

        if ($image === null) {
            return null;
        }

        return str_starts_with($image, '/') && ! str_starts_with($image, '//')
            ? url($image)
            : $image;
    }

    /**
     * The product image without control and invisible characters, or null when
     * nothing printable is left. Scraped image URLs can carry a trailing newline,
     * a tab or a zero width space. Joiners stay, because emoji need them.
     */
    protected function cleanImage(): ?string
    {
        $image = ScrapeUrl::stripInvisibleCharacters((string) $this->image);

        return $image === '' ? null : $image;
    }

    /**
     * Short version of the product title.
     */
    public function titleShort(): Attribute
    {
        return Attribute::make(
            get: fn () => Str::limit($this->title, 20)
        );
    }

    /**
     * Get urls array.
     */
    public function urlsArray(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->urls->pluck('url')->toArray()
        );
    }

    /**
     * Get urls array.
     */
    public function ignoredSearchUrls(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => collect($this->ignored_urls)->merge($this->urls_array)->unique()->values()->toArray()
        );
    }

    /**
     * Were all the last scrapes successful.
     */
    public function isLastScrapeSuccessful(): Attribute
    {
        return Attribute::make(
            get: fn ($value): bool => $this->getPriceCache()
                ->filter(fn (PriceCacheDto $price) => $price->isLastScrapeSuccessful())
                ->count() === $this->getPriceCache()->count()
        );
    }

    /**
     * Whether any in-stock listing matches the price alert. The alert checks
     * each listing on the price the store charges, so this does too, not the
     * unit price in current_price.
     */
    public function isNotifiedPrice(): Attribute
    {
        return Attribute::make(
            get: fn ($value): bool => $this->getPriceCache()
                ->contains(fn (PriceCacheDto $price): bool => $price->matchesNotification($this))
        );
    }

    /**
     * The lowest in-stock pack price. With an explicit currency, only listings
     * whose prices can be compared in that currency are included.
     */
    public function cheapestInStockListing(?string $currency = null): ?PriceCacheDto
    {
        $inStock = $this->getPriceCache()
            ->reject(fn (PriceCacheDto $price): bool => $price->isUnavailable() || $price->getPrice() <= 0);

        if ($currency === null) {
            return $inStock->sortBy(fn (PriceCacheDto $price): float => $price->getPrice())->first();
        }

        $amounts = $inStock->map(fn (PriceCacheDto $price): ?float => $price->priceInCurrency($currency))
            ->filter(fn (?float $amount): bool => $amount !== null)
            ->sort();

        return $amounts->isEmpty() ? null : $inStock->get($amounts->keys()->first());
    }

    /**
     * Get the view url for the product.
     */
    public function getViewUrlAttribute(): ?string
    {
        return $this->action_urls['view'] ?? null;
    }

    /**
     * Get key urls for the product.
     */
    public function getActionUrlsAttribute(): array
    {
        return $this->getKey()
            ? [
                'edit' => route(BaseAction::ROUTE_NAMESPACE.'products.edit', $this, false),
                'view' => route(BaseAction::ROUTE_NAMESPACE.'products.view', $this, false),
                'fetch' => route(BaseAction::ROUTE_NAMESPACE.'products.fetch', $this, false),
            ]
            : [];
    }

    public function getFirstScrapeDateAttribute(): string
    {
        return $this->getPriceCache()
            ->map(fn (PriceCacheDto $price) => $price->getFirstDate())
            ->unique()
            ->values()
            ->sort()
            ->first() ?? $this->created_at->toDateTimeString();
    }

    /**
     * Truncate long titles and strip the site name noise stores append to them.
     * The setter decodes HTML entities once. A migration decoded older titles.
     */
    public function title(): Attribute
    {
        return Attribute::make(
            get: fn ($v) => ScrapeUrl::preSaveTruncate($v),
            set: fn ($v) => ScrapeUrl::preSaveTruncate(ScrapeUrl::preSaveCleanTitle($v))
        );
    }

    /**
     * Replace long images with null.
     */
    public function image(): Attribute
    {
        return Attribute::make(
            get: fn ($v) => $v,
            set: fn ($v) => ScrapeUrl::preSaveMaxLength($v)
        );
    }

    /***************************************************
     * Helpers.
     **************************************************/

    /**
     * Whether the product has a price cache row. The dashboard shows only these
     * products, and every dashboard count starts from them. Some counts also
     * need a current price (DashboardSections::isTracked).
     */
    public function hasPriceCache(): bool
    {
        return isset($this->price_cache[0]);
    }

    /**
     * The listings without a price cache row, including offers with no saved price.
     *
     * @return Collection<int, Url>
     */
    public function urlsWithoutPriceCache(): Collection
    {
        $cachedUrlIds = $this->getPriceCache()->map(fn (PriceCacheDto $price): ?int => $price->getUrlId())->filter()->all();

        /** @var Collection<int, Url> $urls */
        $urls = $this->urls;

        return $urls->reject(fn (Url $url): bool => in_array($url->id, $cachedUrlIds, true))->values();
    }

    /** @return Collection<int, Url> */
    public function failedUrlsWithoutPriceCache(): Collection
    {
        return $this->urlsWithoutPriceCache()->filter(fn (Url $url): bool => $url->last_check_failed === true);
    }

    /** @return HasMany<Url, $this> */
    public function availabilityAlertUrls(): HasMany
    {
        return $this->urls()->when(! $this->notify_in_stock, fn ($urls) => $urls->where('notify_when_available', true));
    }

    public function availabilityAlertScope(): AvailabilityAlertScope
    {
        if ($this->notify_in_stock) {
            return AvailabilityAlertScope::All;
        }

        $selected = $this->relationLoaded('urls')
            ? $this->urls->contains('notify_when_available', true)
            : $this->availabilityAlertUrls()->exists();

        return $selected ? AvailabilityAlertScope::Selected : AvailabilityAlertScope::Off;
    }

    /**
     * The order of price cache rows: in stock first, then the lowest unit price.
     * On a tie the oldest listing comes first. Insights breaks ties the same way.
     * The stored cache and getPriceCache() both use it, so the API and the UI agree.
     *
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private static function comparePriceCacheRows(array $left, array $right): int
    {
        $leftStatus = StockStatus::fromScrapedValue($left['availability'] ?? null)->getSortOrder();
        $rightStatus = StockStatus::fromScrapedValue($right['availability'] ?? null)->getSortOrder();

        if ($leftStatus !== $rightStatus) {
            return $leftStatus <=> $rightStatus;
        }

        $leftPrice = (float) data_get($left, 'unit_price', data_get($left, 'price', 0));
        $rightPrice = (float) data_get($right, 'unit_price', data_get($right, 'price', 0));

        return ($leftPrice <=> $rightPrice) ?: ((int) ($left['url_id'] ?? 0) <=> (int) ($right['url_id'] ?? 0));
    }

    /**
     * Get the price cache for this product.
     *
     * @return Collection<int, PriceCacheDto>
     */
    public function getPriceCache(): Collection
    {
        $raw = $this->attributes['price_cache'] ?? null;
        $schedule = [$this->paused, $this->status, $this->refresh_interval];

        if ($this->priceCacheMemo !== null && $this->priceCacheMemo['raw'] === $raw && $this->priceCacheMemo['schedule'] === $schedule) {
            return $this->priceCacheMemo['value'];
        }

        $overdueBefore = $this->checkOverdueBefore();

        $value = collect($this->price_cache)
            ->sort(self::comparePriceCacheRows(...))
            ->map(fn ($price) => PriceCacheDto::fromArray($price)->setCheckOverdueBefore($overdueBefore))
            ->values();

        $this->priceCacheMemo = ['raw' => $raw, 'schedule' => $schedule, 'value' => $value];

        return $value;
    }

    /**
     * Get the price aggregate for this product via getPriceCache().
     */
    public function getPriceCacheAggregate(string $method = 'avg', ?int $urlId = null): float|int
    {
        $cache = $this->getPriceCache();

        if ($urlId) {
            $cache = $cache->filter(fn (PriceCacheDto $price) => $price->getUrlId() === $urlId);
        }

        $values = $cache->map(fn (PriceCacheDto $price) => $price->getHistory()->values()->toArray())
            ->flatten()
            ->filter(fn ($value) => $value > 0);

        return $values->isEmpty() ? 0 : round($values->{$method}(), 2);
    }

    /**
     * Build a price cache array.
     */
    public function buildPriceCache(): Collection
    {
        // Raw history in each store's own currency, kept for the original price, and the
        // history converted into the default currency when conversion is on.
        $history = $this->getPriceHistory(convert: false);
        $converter = CurrencyConverter::new();
        $convertedHistory = $converter->isEnabled() ? $this->getPriceHistory() : $history;

        // Include out-of-stock URLs that have no price history (e.g. price 0).
        /** @var EloquentCollection<int, Url> $outOfStockUrls */
        $outOfStockUrls = $this->urls()
            ->whereNotNull('availability')
            ->whereNotIn('id', $history->keys())
            ->with('store')
            ->get();

        /** @var EloquentCollection<int, Url> $urls */
        $urls = $this->urls()->whereIn('id', $history->keys())->with('store')->get()->merge($outOfStockUrls);

        /** @var Collection<int, array<string, mixed>> $priceCache */
        $priceCache = $urls
            ->filter(function (Url $url): bool {
                return $url->store !== null;
            })
            ->map(function (Url $url) use ($history, $convertedHistory, $converter): array {
                /** @var Collection $rawHistory */
                $rawHistory = $history->get($url->getKey(), collect());
                /** @var Store $store */
                $store = $url->store;

                $convert = $converter->shouldConvert($store->currency);
                /** @var Collection $urlHistory */
                $urlHistory = $convertedHistory->get($url->getKey(), collect());

                // Get last scraped price.
                /** @var ?Price $lastScrapedPrice */
                $lastScrapedPrice = $url->prices()->latest('id')->first();
                $lastScrapedTimestamp = $lastScrapedPrice?->created_at;
                $adjustedPrice = $lastScrapedPrice?->adjusted_price;

                // Build trend, current price vs average price (skip for URLs with no history).
                $trend = $urlHistory->isEmpty()
                    ? Trend::None->value
                    : Trend::calculateTrend(
                        $urlHistory->last(),
                        $urlHistory->values()->avg(),
                        $urlHistory->values()->min(),
                    );

                $rawPrice = $rawHistory->isEmpty() ? 0 : $rawHistory->last();
                $rawUnitPrice = $lastScrapedPrice->unit_price ?? $rawPrice;

                // Build output suitable for dto.
                $cache = [
                    'store_id' => $store->getKey(),
                    'store_name' => $store->name,
                    'url_id' => $url->getKey(),
                    'url' => $url->buy_url,
                    'trend' => $trend,
                    'price' => $urlHistory->isEmpty() ? 0 : $urlHistory->last(),
                    'unit_price' => $lastScrapedPrice->unit_price ?? ($urlHistory->isEmpty() ? 0 : $urlHistory->last()),
                    'price_factor' => ($f = $url->price_factor ?: 1) == (int) $f ? (int) $f : $f,
                    'history' => $urlHistory->toArray(),
                    'last_scrape' => $lastScrapedTimestamp?->toDateTimeString(),
                    'last_checked' => $url->last_checked_at?->toDateTimeString(),
                    'check_failed' => $url->last_check_failed,
                    'check_reason' => $url->last_check_reason?->value,
                    'locale' => $store->locale,
                    'currency' => $store->currency,
                    'unit_of_measure' => $this->unit_of_measure,
                    'availability' => $url->getAvailabilityStatus()?->value,
                    'variant' => $url->variantLabel(),
                    'price_breakdown' => $adjustedPrice?->isAdjusted() ? $adjustedPrice->toBreakdownArray() : null,
                ];

                if (! $convert) {
                    return $cache;
                }

                // Rate of the latest price, for showing how the price was converted.
                $rateDate = $rawHistory->keys()->last() ?? $lastScrapedTimestamp;

                return array_merge($cache, [
                    'unit_price' => $lastScrapedPrice
                        ? $converter->convertPrice($lastScrapedPrice, 'unit_price')
                        : ($urlHistory->isEmpty() ? 0 : $urlHistory->last()),
                    'locale' => $converter->targetLocale(),
                    'currency' => $converter->targetCurrency(),
                    'original_price' => $rawPrice,
                    'original_unit_price' => $rawUnitPrice,
                    'original_locale' => $store->locale,
                    'original_currency' => $store->currency,
                    'exchange_rate' => $converter->rate($store->currency, $rateDate),
                ]);
            })
            ->sort(self::comparePriceCacheRows(...))
            ->values();

        return $priceCache;
    }

    public function getAggregateRange(): array
    {
        return once(function () {
            $dailyPrices = [];

            $this->getPriceCache()
                ->each(function (PriceCacheDto $price) use (&$dailyPrices) {
                    $price->getHistory()
                        ->each(function ($price, $date) use (&$dailyPrices) {
                            $dailyPrices[$date][] = $price;
                        });
                });

            $data = [];
            foreach ($dailyPrices as $date => $prices) {
                $min = min($prices);
                $max = max($prices);
                $avg = round((array_sum($prices) / count($prices)), 2);

                $data['max'][$date] = $max - $avg;
                $data['avg'][$date] = $avg - $min;
                $data['min'][$date] = $min;
            }

            return $data;
        });
    }

    public function getAllPricesQuery(): Builder
    {
        return DB::table('prices')
            ->select(
                'prices.id',
                'prices.price',
                'prices.unit_price',
                'prices.price_factor',
                'prices.created_at',
                'urls.id as url_id',
                'urls.store_id',
                'prices.store_id as price_store_id'
            )
            ->join('urls', 'prices.url_id', '=', 'urls.id')
            ->where('urls.product_id', $this->id)
            ->orderByDesc('prices.created_at');
    }

    /**
     * Update all prices for this product.
     *
     * @return EloquentCollection<int, Url> the URLs that failed to scrape (empty = full success)
     */
    public function updatePrices(): EloquentCollection
    {
        $stockAlerts = new StockAlertBatch($this);
        try {
            $failed = $this->urls
                ->filter(fn (Url $url) => $url->updatePrice(rebuildInsights: false, stockAlerts: $stockAlerts) === null) // @pun-ignore analyse/types/argument
                ->values();

            $this->updatePriceCache();
            $this->updateInsightsCache();

            return $failed; // @pun-ignore analyse/types/return
        } finally {
            $stockAlerts->sendAfterCommit();
        }
    }

    /**
     * Build the materialized insights payload for this product.
     *
     * @return array<string, mixed>
     */
    public function buildInsightsCache(): array
    {
        return ProductInsights::build($this)->toArray();
    }

    /**
     * Recompute and persist the insights cache. Heavy: rebuilds the full
     * insights tree (a year of price history + all calculators).
     */
    public function updateInsightsCache(): void
    {
        $state = $this->withPriceHistoryLock(function (Product $product): array {
            $product->forceFill(['insights_cache' => $product->buildInsightsCache()])->saveQuietly();
            ProductListSegments::forget((int) $product->user_id);

            return $product->only(['insights_cache', 'updated_at']);
        });

        $this->forceFill($state)->syncOriginalAttributes(array_keys($state));
        $this->unsetRelations();
    }

    /**
     * Update the price cache for this product.
     */
    public function updatePriceCache(): void
    {
        $state = $this->withPriceHistoryLock(function (Product $product): array {
            $priceCache = $product->buildPriceCache()->toArray();
            $currentPrice = collect($priceCache)
                ->first(fn (array $item) => StockStatus::fromScrapedValue($item['availability'] ?? null)->isUnavailable() === false)['unit_price'] ?? 0;

            // Cache maintenance must not change the next scheduled scrape.
            $product->forceFill(['price_cache' => $priceCache, 'current_price' => $currentPrice])->saveQuietly();
            ProductListSegments::forget((int) $product->user_id);

            return $product->only(['price_cache', 'current_price', 'updated_at']);
        });

        $this->forceFill($state)->syncOriginalAttributes(array_keys($state));
        $this->unsetRelations();
    }

    /**
     * Serialize history writes and derived-cache calculation for one product.
     * Acquire this lock before reading history so MySQL's transaction snapshot
     * cannot predate a writer that was holding the lock.
     * The callback receives a fresh, locked Product and may be retried on a
     * concurrency error; keep network requests and external side effects outside it.
     *
     * @template T
     *
     * @param  callable(Product): T  $callback
     * @return T
     */
    public function withPriceHistoryLock(callable $callback): mixed
    {
        return $this->getConnection()->transaction(function () use ($callback) {
            /** @var Product $product */
            $product = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $callback($product);
        }, 3);
    }

    /**
     * Get the price history for this product, keyed by URL id then Y-m-d.
     *
     * Each day holds the last price recorded that day, which is the price the
     * store charged at the end of the day. The cards show the latest price, so
     * today's value in the history is the same price the cards show.
     *
     * When currency conversion is on, each URL's history is converted into the
     * default currency using each day's rate. Pass $convert false for the prices
     * in each store's own currency. An explicit target excludes prices without a rate.
     */
    public function getPriceHistory(string $column = 'price', bool $convert = true, ?string $targetCurrency = null): Collection
    {
        $priceColumn = $column === 'unit_price' ? 'unit_price' : 'price';

        $prices = $this->getAllPricesQuery()
            ->whereDate('prices.created_at', '>=', now()->subYear())
            ->where('prices.price', '>', 0)
            ->orderBy('prices.created_at')
            ->get();

        $converter = CurrencyConverter::new();
        $converting = $convert && $converter->isEnabled();
        $currencies = $converter->storeCurrencies($prices->flatMap(fn ($row): array => [$row->price_store_id, $row->store_id]));

        // A URL can move to a store in another currency, and it keeps its old prices.
        // Keep only the prices in the currency of the URL's current store. A price
        // that is converted is in the default currency.
        $inCurrency = function (?int $storeId) use ($converting, $converter, $currencies): ?string {
            $currency = $currencies->get($storeId);

            return $converting && $converter->shouldConvert($currency) ? $converter->targetCurrency() : ($currency === null ? null : strtoupper($currency));
        };
        if ($targetCurrency === null) {
            $prices = $prices
                ->filter(fn (object $row): bool => $inCurrency($row->price_store_id ?? $row->store_id) === $inCurrency($row->store_id))
                ->values();
        }

        // Convert each observation with the currency of the store it was recorded at
        // (a URL can move to another store) and the rate of its own date.
        if ($targetCurrency !== null || $converting) {
            $prices = $prices->filter(function (object $row) use ($converter, $currencies, $priceColumn, $targetCurrency): bool {
                $currency = $currencies->get($row->price_store_id ?? $row->store_id);
                $value = (float) ($row->{$priceColumn} ?? $row->price);

                if ($targetCurrency !== null) {
                    $converted = $converter->convertBetween($value, $currency ?? $converter->targetCurrency(), $targetCurrency, $row->created_at);
                    if ($converted === null) {
                        return false;
                    }

                    $row->{$priceColumn} = $converted;
                } elseif ($converter->shouldConvert($currency)) {
                    // A price saved without a unit price is its own unit price, as in
                    // CurrencyConverter::convertPrice(). A recorded 0 is kept.
                    $row->{$priceColumn} = $converter->convert($value, (string) $currency, $row->created_at) ?? $value;
                }

                return true;
            });
        }

        return $prices
            ->groupBy('url_id')
            ->mapWithKeys(function ($prices, int $storeId) use ($priceColumn) {
                // The last price of each day for this listing.
                $storeHistory = $prices->sortBy([['created_at', 'asc'], ['id', 'asc']])
                    ->groupBy(fn (object $row): string => Carbon::parse($row->created_at)->toDateString())
                    // A price saved without a unit price is its own unit price.
                    ->map(fn (Collection $day): mixed => $day->last()->{$priceColumn} ?? $day->last()->price);

                return [$storeId => $storeHistory->sortKeys()];
            });
    }

    /**
     * Get the cached price history for this product.
     */
    public function getPriceHistoryCached(string $column = 'price'): Collection
    {
        if ($column === 'unit_price') {
            return $this->getPriceHistory('unit_price');
        }

        return $this->getPriceCache()->mapWithKeys(fn (PriceCacheDto $price) => [
            $price->getUrlId() => $price->getHistory(),
        ]);
    }

    public function shouldNotifyOnPrice(Price $price, ?string $currency = null): bool
    {
        $converter = CurrencyConverter::new();
        if (! empty($this->notify_price)) {
            $amount = $converter->convertBetween(
                (float) $price->price,
                $currency ?? $price->store?->currency ?? $converter->targetCurrency(),
                $this->targetPriceCurrency(),
                $price->created_at,
            );
            if ($amount !== null && $amount <= (float) $this->notify_price) {
                return true;
            }
        }

        if (! empty($this->notify_percent)) {
            $priceValue = $converter->convertPrice($price);
            // Get first price. Keep it, because each listing check needs it.
            if ($this->firstPriceMemo === null) {
                /** @var ?Price $oldest */
                $oldest = $this->prices()->oldest('prices.created_at')->first();
                $this->firstPriceMemo = $oldest;
            }
            $firstPriceModel = $this->firstPriceMemo;
            $firstPrice = $firstPriceModel ? $converter->convertPrice($firstPriceModel) : null;

            // No first price, can't calculate percent.
            if (is_null($firstPrice)) {
                return false;
            }

            // Calculate percent.
            $notifyPrice = $firstPrice - ($firstPrice * ($this->notify_percent / 100));

            // Check if percent is greater than notify percent.
            return $priceValue <= $notifyPrice;
        }

        return false;
    }

    /**
     * Notify on every change from the previous price of the same URL, up or down (#212).
     */
    public function shouldNotifyOnPriceChange(Price $price): bool
    {
        return $this->notify_on_change && ($price->url?->hasObservedPriceChange($price) ?? false);
    }
}
