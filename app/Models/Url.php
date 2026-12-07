<?php

namespace App\Models;

use App\Actions\CreateStoreAction;
use App\Dto\PriceAdjustmentsDto;
use App\Dto\VariantDto;
use App\Dto\VariantFilterDto;
use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Events\AvailabilityChangedEvent;
use App\Rules\PublicHttpUrl;
use App\Services\AiConfigHealer;
use App\Services\AiScrapeEnhancer;
use App\Services\AutoCreateStore;
use App\Services\CurrencyConverter;
use App\Services\ExaOfferReader;
use App\Services\Helpers\AffiliateHelper;
use App\Services\Helpers\CurrencyHelper;
use App\Services\OfferUrl;
use App\Services\ProductListSegments;
use App\Services\ScrapeUrl;
use App\Services\SearchOfferVerifier;
use App\Services\StockAlertBatch;
use App\Services\VariantMatcher;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\UrlFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Symfony\Component\Intl\Currencies;

/**
 * Product URL.
 *
 * @property ?string $url
 * @property ?string $url_normalized
 * @property float $price_factor
 * @property bool $ignore_shipping
 * @property ?Carbon $last_checked_at
 * @property ?bool $last_check_failed
 * @property ?CheckFailureReason $last_check_reason
 * @property string $product_name_short
 * @property string $store_name
 * @property string $buy_url
 * @property string $product_url
 * @property string $average_price
 * @property string $latest_price_formatted
 * @property ?Store $store
 * @property ?Product $product
 * @property ?int $store_id
 * @property ?int $product_id
 * @property ?StockStatus $availability
 * @property ?array{price: float, currency: string, checked_at: string} $pending_offer_quote
 * @property bool $notify_when_available
 * @property ?array<string, mixed> $variant
 * @property Collection $prices
 * @property Carbon $updated_at
 * @property Carbon $created_at
 */
class Url extends Model
{
    /** @use HasFactory<UrlFactory> */
    use HasFactory;

    public static function booted()
    {
        static::saving(function (Url $url) {
            $url->url_normalized = static::normalizeForMatch((string) $url->url) ?: null;
        });

        static::deleted(function (Url $url) {
            $url->prices()->delete();
            $url->product->updatePriceCache();
        });
    }

    protected $guarded = [];

    /**
     * See self::variantScrapeState().
     */
    protected const string VARIANT_SCRAPE_OK = 'ok';

    protected const string VARIANT_SCRAPE_FAILED = 'failed';

    protected const string VARIANT_SCRAPE_STALE = 'stale';

    public function casts(): array
    {
        return [
            'updated_at' => 'datetime',
            'created_at' => 'datetime',
            'availability' => StockStatus::class,
            'variant' => 'array',
            'ignore_shipping' => 'boolean',
            'last_checked_at' => 'datetime',
            'last_check_failed' => 'boolean',
            'last_check_reason' => CheckFailureReason::class,
            'pending_offer_quote' => 'array',
            'notify_when_available' => 'boolean',
        ];
    }

    /**
     * The variant this URL tracks (eg size "Small"), or null to track the page as a whole.
     */
    public function getVariantFilter(): ?VariantFilterDto
    {
        return VariantFilterDto::fromArray(is_array($this->variant) ? $this->variant : null);
    }

    public function variantLabel(): ?string
    {
        return $this->getVariantFilter()?->label();
    }

    /***************************************************
     * Relationships.
     **************************************************/

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class)->latest('created_at');
    }

    public function latestPrice(): HasMany
    {
        return $this->prices()->limit(1);
    }

    /***************************************************
     * Attributes.
     **************************************************/

    public function productNameShort(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->product->title_short ?? 'Unknown'
        );
    }

    public function storeName(): Attribute
    {
        return Attribute::make(
            get: fn () => Str::limit(($this->store->name ?? 'Missing store'), 100)
        );
    }

    public function offerStoreName(): string
    {
        return $this->store->name ?? self::normalizeHost((string) parse_url((string) $this->url, PHP_URL_HOST));
    }

    protected function buyUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => AffiliateHelper::new()->parseUrl($this->url)
        );
    }

    protected function productUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->product?->action_urls['view'] ?? '/'
        );
    }

    protected function latestPriceFormatted(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                /** @var ?Price $latest */
                $latest = $this->latestPrice()->first();

                return CurrencyConverter::new()->formatWithOriginal(
                    (float) ($latest->price ?? 0),
                    $this->store?->currency,
                    $this->store?->locale,
                    $latest?->created_at
                );
            }
        );
    }

    /**
     * Price trend for lowest priced store.
     */
    public function averagePrice(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                $avg = $this->prices()->avg('price') ?? 0;

                return CurrencyHelper::toString(round($avg, 2));
            },
        );
    }

    /***************************************************
     * Helpers.
     **************************************************/

    /**
     * Build the normalised key used to decide whether two URLs point at the same
     * product page.
     *
     * Rule: lowercase host without a leading "www.", plus the lowercased path with
     * trailing slashes removed, plus the surviving query parameters sorted and
     * joined. Scheme, port, userinfo and fragment are discarded. Returns an empty
     * string for anything unparseable - callers must coerce that to NULL before
     * persisting, or every malformed row would share one key.
     *
     * The tracking-parameter denylist lives in config/url_matching.php. It is
     * internal only: it is never exposed in an API response and has no client-side
     * mirror, so it can be extended freely. Changing it does invalidate every
     * stored `url_normalized` value - run `urls:renormalize` afterwards.
     */
    public static function normalizeForMatch(string $url): string
    {
        $input = trim($url);

        if ($input === '') {
            return '';
        }

        if (! preg_match('/^[a-zA-Z][a-zA-Z0-9+.\-]*:\/\//', $input)) {
            $input = 'https://'.$input;
        }

        // Recent URI parsers encode invalid host characters instead of rejecting them.
        $rawHost = parse_url($input, PHP_URL_HOST);
        if (! is_string($rawHost) || preg_match('/[\x00-\x20\x7f%]/', $rawHost)) {
            return '';
        }

        try {
            $uri = Uri::of($input);
        } catch (\Throwable) {
            return '';
        }

        $host = static::normalizeHost((string) $uri->host());

        if ($host === '') {
            return '';
        }

        $path = $uri->path();
        $path = $path === '/' ? '' : '/'.Str::lower($path);

        $query = static::filterTrackingParams((string) $uri->query()->value());

        return Str::substr($host.$path.($query === '' ? '' : '?'.$query), 0, 255);
    }

    /**
     * Normalise a bare host: drop any port, lowercase, strip one leading "www.".
     * Shared by normalizeForMatch() and the stores `filter[domain]` so there is a
     * single host rule rather than two.
     */
    public static function normalizeHost(string $host): string
    {
        $host = trim($host);

        if ($host === '') {
            return '';
        }

        $host = Str::lower(Str::before($host, ':'));

        return Str::startsWith($host, 'www.') ? Str::substr($host, 4) : $host;
    }

    /**
     * Drop tracking parameters from a raw query string and sort what remains.
     * Tokens are kept verbatim, so "?foo" stays "foo" and "?foo=" stays "foo=".
     */
    protected static function filterTrackingParams(string $query): string
    {
        if (trim($query) === '') {
            return '';
        }

        $exact = static::configuredList('url_matching.tracking_params');
        $prefixes = static::configuredList('url_matching.tracking_param_prefixes');

        return collect(explode('&', Str::lower($query)))
            ->reject(function (string $token) use ($exact, $prefixes): bool {
                $key = Str::before($token, '=');

                if ($key === '') {
                    return true;
                }

                return in_array($key, $exact, true)
                    || ($prefixes !== [] && Str::startsWith($key, $prefixes));
            })
            ->sort(SORT_STRING)
            ->values()
            ->implode('&');
    }

    /**
     * Read a denylist from config, trimmed, lowercased, de-duplicated and with
     * empties removed, so a messy env value behaves.
     *
     * @return array<int, string>
     */
    protected static function configuredList(string $key): array
    {
        return collect(Arr::wrap(config($key, [])))
            ->map(fn ($value): string => Str::lower(trim((string) $value)))
            ->filter(fn (string $value): bool => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Recompute `url_normalized` for every row and return how many rows changed.
     *
     * Writes through the query builder so no model events fire and `updated_at` is
     * left alone. Shared by the backfill migration and the `urls:renormalize`
     * command, which must be run after any change to the tracking-param denylist -
     * stored keys are computed at save time and go stale otherwise.
     */
    public static function renormalizeAll(): int
    {
        $changed = 0;

        static::query()
            ->select(['id', 'url', 'url_normalized'])
            ->chunkById(500, function ($urls) use (&$changed): void {
                /** @var Url $url */
                foreach ($urls as $url) {
                    $normalized = static::normalizeForMatch((string) $url->url) ?: null;

                    if ($normalized === $url->url_normalized) {
                        continue;
                    }

                    static::query()
                        ->whereKey($url->getKey())
                        ->toBase()
                        ->update(['url_normalized' => $normalized]);

                    $changed++;
                }
            });

        return $changed;
    }

    public function scrape(): array
    {
        return $this->url ? ScrapeUrl::new($this->url)->scrape(['variant' => $this->getVariantFilter(), 'use_cache' => false]) : [];
    }

    public function getAvailabilityStatus(): ?StockStatus
    {
        if ($this->availability instanceof StockStatus) {
            return $this->availability;
        }

        $availability = $this->getRawOriginal('availability');

        if (is_string($availability) && $availability !== '') {
            return StockStatus::fromScrapedValue($availability);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $variant  the variant to track, see VariantFilterDto
     */
    public static function createFromUrl(
        string $url,
        ?int $productId = null,
        ?int $userId = null,
        bool $createStore = true,
        float $priceFactor = 1,
        ?array $variant = null,
        bool $ignoreShipping = false,
        bool $allowPending = false,
        ?string $pendingTitle = null,
    ): Url|false
    {
        $variant = VariantFilterDto::fromArray($variant);

        $userId = $userId ?? auth()->id();

        // A user can only add a URL to their own product. Without a user (console,
        // seeders), the caller is trusted.
        if ($productId && $userId && ! Product::query()->whereKey($productId)->where('user_id', $userId)->exists()) {
            throw new AuthorizationException(__('The product does not belong to this user.'));
        }

        ['store' => $store, 'scrape' => $scrape, 'isUnavailable' => $isUnavailable] = self::scrapeAndResolveStore($url, $createStore, $userId, $variant, $allowPending);

        if (! $store || data_get($scrape, ScrapeUrl::VARIANT_ERROR_KEY) || (! data_get($scrape, 'price') && ! $isUnavailable)) {
            if ($allowPending && $userId && ($store || $createStore)) {
                return self::trackPendingOffer($url, $userId, $productId, $pendingTitle, $priceFactor, $variant?->toArray(), $ignoreShipping);
            }

            return false;
        }

        if (is_null($productId)) {
            if (! $userId) {
                throw new AuthorizationException(__('User is required to create a product.'));
            }

            $image = data_get($scrape, 'image');

            $productId = Product::create([
                'title' => ScrapeUrl::preSaveCleanTitle(data_get($scrape, 'title'), $store->name),
                'image' => strlen($image) < ScrapeUrl::MAX_STR_LENGTH ? $image : null,
                'user_id' => $userId,
                'favourite' => true,
            ])->id;
        }

        /** @var Url $urlModel */
        $urlModel = self::create([
            'url' => $url,
            'store_id' => $store->getKey(),
            'product_id' => $productId,
            'price_factor' => $priceFactor,
            'variant' => $variant?->toArray(),
            'ignore_shipping' => $ignoreShipping,
        ]);

        $urlModel->updatePrice(data_get($scrape, 'price'), $scrape);

        return $urlModel;
    }

    /** Add a URL using the evidence revalidated by the caller in this request. */
    public static function addVerifiedOffer(Product $product, Store $store, array $offer): ?self
    {
        if (empty($offer['verified_offer']) || $offer['price_currency'] !== $store->currency) {
            return null;
        }

        return $product->withPriceHistoryLock(function (Product $product) use ($store, $offer): self {
            $url = $product->urls()->firstOrCreate(
                ['url' => $offer['url']],
                ['store_id' => $store->id, 'price_factor' => 1],
            );
            if ($url->wasRecentlyCreated) {
                $url->updatePrice($offer['price'], [
                    'price' => $offer['price'], 'availability' => $offer['availability'],
                    ScrapeUrl::STRUCTURED_STOCK_KEY => $offer['availability'], 'store' => $store,
                ]);
            }

            return $url;
        });
    }

    /**
     * Save an explicitly selected product URL without creating a store or an initial price.
     *
     * @param  array<string, mixed>|null  $variant
     */
    public static function trackPendingOffer(
        string $url,
        int $userId,
        ?int $productId = null,
        ?string $title = null,
        float $priceFactor = 1,
        ?array $variant = null,
        bool $ignoreShipping = false,
        ?array $observedOffer = null,
        bool $notifyWhenAvailable = false,
    ): Url|false {
        $normalized = self::normalizeForMatch($url);
        if ($normalized === '' || ! OfferUrl::isPage($url) || OfferUrl::isListing($url)
            || blank(trim((string) parse_url($url, PHP_URL_PATH), '/'))
            || Validator::make(['url' => $url], ['url' => [app(PublicHttpUrl::class)]])->fails()) {
            return false;
        }

        $filter = VariantFilterDto::fromArray($variant);
        $attributes = [
            'url' => $url,
            'price_factor' => $priceFactor,
            'ignore_shipping' => $ignoreShipping,
            'variant' => $filter?->toArray(),
        ];

        if ($productId === null) {
            if (blank($title)) {
                return false;
            }

            return DB::transaction(function () use ($userId, $title, $attributes, $observedOffer, $notifyWhenAvailable): Url {
                $product = Product::create([
                    'user_id' => $userId,
                    'title' => Str::limit(trim($title), ScrapeUrl::MAX_STR_LENGTH),
                    'favourite' => true,
                ]);

                $listing = $product->urls()->make($attributes);
                $listing->saveObservedOffer($observedOffer, $notifyWhenAvailable);

                return $listing;
            });
        }

        $product = Product::query()->where('user_id', $userId)->find($productId);
        if (! $product) {
            throw new AuthorizationException(__('The product does not belong to this user.'));
        }

        return $product->withPriceHistoryLock(function (Product $product) use ($normalized, $filter, $attributes, $observedOffer, $notifyWhenAvailable): Url {
            $listing = $product->urls()->where('url_normalized', $normalized)->get()
                ->first(fn (Url $url): bool => $url->getVariantFilter()?->key() === $filter?->key())
                ?? $product->urls()->make($attributes);
            $listing->saveObservedOffer($observedOffer, $notifyWhenAvailable);

            return $listing;
        });
    }

    private function saveObservedOffer(?array $observation, bool $notifyWhenAvailable): void
    {
        if ($notifyWhenAvailable) {
            $this->notify_when_available = true;
        }
        if ($observation && $this->store_id === null && $this->getVariantFilter() === null) {
            $this->applyPendingObservation($observation);
        }
        if (! $this->exists || $this->isDirty()) {
            $this->save();
        }
    }

    /** Keep a storefront quote available while the listing awaits a purchasable offer. */
    private function applyPendingObservation(array $observation): void
    {
        if (empty($observation['checked_at'])) {
            return;
        }
        $checkedAt = Carbon::parse($observation['checked_at']);
        if ($this->last_checked_at?->gt($checkedAt) && ! $this->last_check_failed) {
            return;
        }

        $status = StockStatus::tryFrom((string) ($observation['availability'] ?? ''));
        if ($status?->isUnavailable()) {
            $this->availability = $status;
        }
        $price = (float) ($observation['price'] ?? 0);
        $currency = (string) ($observation['currency'] ?? '');
        $lastQuote = $this->pending_offer_quote['checked_at'] ?? null;
        if (is_finite($price) && $price > 0 && Currencies::exists($currency)
            && ($lastQuote === null || $checkedAt->gte(Carbon::parse($lastQuote)))) {
            $this->pending_offer_quote = ['price' => $price, 'currency' => $currency, 'checked_at' => $checkedAt->toIso8601String()];
        }
    }

    private function lastResearchObservation(?int $userId): ?array
    {
        $key = OfferUrl::normalize((string) $this->url);

        return $key === null || $this->getVariantFilter() !== null ? null
            : UrlResearch::observationsFor($userId, [$key])->get($key)?->offerObservation();
    }

    public function setAvailabilityAlert(bool $enabled): bool
    {
        return $this->product?->withPriceHistoryLock(function (Product $product) use ($enabled): bool {
            if ($product->notify_in_stock) {
                return false;
            }

            $url = $product->urls()->findOrFail($this->getKey());
            $url->saveAvailabilityAlert($enabled, $product->user_id);
            ProductListSegments::forget((int) $product->user_id);

            return true;
        }) ?? false;
    }

    public function saveAvailabilityAlert(bool $enabled, ?int $ownerId): void
    {
        if ($enabled && $this->store_id === null && ($observation = $this->lastResearchObservation($ownerId))) {
            $this->applyPendingObservation($observation);
        }

        $this->notify_when_available = $enabled;
        $this->save();
    }

    /**
     * Re-point this URL to a new address, keeping the record (and therefore its price
     * history) intact. The store is re-resolved from the new domain and a fresh price is
     * scraped and appended. Fails closed: on an invalid/unresolvable URL the record is
     * left untouched and `false` is returned.
     *
     * With $silentStockChange the new page's stock is saved without an
     * AvailabilityChangedEvent, eg when the same edit also changed the tracked variant:
     * the user changed what is tracked, nothing came back in stock.
     */
    public function changeUrl(string $newUrl, bool $createStore = true, bool $silentStockChange = false): bool
    {
        $newUrl = trim($newUrl);

        if ($newUrl === '' || ! filter_var($newUrl, FILTER_VALIDATE_URL)) {
            return false;
        }

        if ($newUrl === $this->url) {
            return true;
        }

        ['store' => $store, 'scrape' => $scrape, 'isUnavailable' => $isUnavailable] = self::scrapeAndResolveStore($newUrl, $createStore, $this->product?->user_id, $this->getVariantFilter());

        if (! $store || data_get($scrape, ScrapeUrl::VARIANT_ERROR_KEY) || (! data_get($scrape, 'price') && ! $isUnavailable)) {
            return false;
        }

        $wasPending = $this->store_id === null;
        $this->forceFill([
            'url' => $newUrl,
            'store_id' => $store->getKey(),
            'pending_offer_quote' => null,
        ]);

        if ($silentStockChange || $wasPending) {
            $this->setStockFromScrape($scrape, $store);
        }

        $this->save();

        $this->updatePrice(data_get($scrape, 'price'), $scrape);

        return true;
    }

    /**
     * Whether a submitted variant (from a form or the API) tracks a different variant
     * from the current one. Order, case and separators don't count, so ["black", "small"]
     * is the same variant as ["Small", "Black"].
     *
     * @param  array<string, mixed>|null  $variant
     */
    public function variantDiffers(?array $variant): bool
    {
        return VariantFilterDto::fromArray($variant)?->key() !== $this->getVariantFilter()?->key();
    }

    /**
     * Set the stock status from a scrape without dispatching an AvailabilityChangedEvent.
     * Used when what the URL tracks changed, so the new status is a fresh baseline rather
     * than a stock change. The caller saves.
     *
     * @param  array<string, mixed>  $scrape
     */
    protected function setStockFromScrape(array $scrape, ?Store $store = null): void
    {
        $status = ScrapeUrl::resolveStockStatus($scrape, data_get($store ?? $this->store, 'scrape_strategy.availability'));
        $this->availability = $status->isUnavailable() ? $status : null;
    }

    /**
     * Change the variant this URL tracks (null to track the page as a whole) and refresh
     * its stock and price straight away. The stock change is saved without an
     * AvailabilityChangedEvent: the user changed what is tracked, nothing came back in
     * stock.
     *
     * The new variant is only saved once a scrape says what its stock is. When the
     * scrape fails, or the store lists no variants, nothing changes and false is
     * returned. So the stored stock status always belongs to the stored variant, and a
     * later fetch can't mistake the new variant's stock for a change of the old one's.
     *
     * @param  array<string, mixed>|null  $variant
     */
    public function changeVariant(?array $variant): bool
    {
        $filter = VariantFilterDto::fromArray($variant);

        // The same variant, perhaps spelt differently. Keep the new spelling, but leave
        // its stock alone so a real back-in-stock alert isn't lost.
        if (! $this->variantDiffers($variant)) {
            if ($filter?->toArray() != $this->getVariantFilter()?->toArray()) {
                $this->variant = $filter?->toArray();
                $this->save();
                $this->product?->updatePriceCache();
            }

            return true;
        }

        $previous = $this->variant;
        $this->variant = $filter?->toArray();

        $scrape = $this->scrape();
        $confirmed = $scrape
            && ! data_get($scrape, ScrapeUrl::VARIANT_ERROR_KEY)
            && ($filter ? ScrapeUrl::hasVariantResult($scrape) : filled(data_get($scrape, 'title')));

        if (! $confirmed) {
            $this->variant = $previous;

            return false;
        }

        $this->setStockFromScrape($scrape);
        $this->pending_offer_quote = null;
        $this->save();

        $this->updatePrice(data_get($scrape, 'price'), $scrape);
        $this->product?->updatePriceCache();

        return true;
    }

    /**
     * Scrape a URL and resolve its Store, using AI self-healing as a fallback when a
     * normal scrape would not yield a usable store/price.
     *
     * @return array{store: ?Store, scrape: array<string, mixed>, isUnavailable: bool}
     */
    protected static function scrapeAndResolveStore(string $url, bool $createStore = true, ?int $userId = null, ?VariantFilterDto $variant = null, bool $allowPending = false): array
    {
        // Check again when a queued job or a saved search result is consumed.
        if (Validator::make(['url' => $url], ['url' => [app(PublicHttpUrl::class)]])->fails()) {
            return ['store' => null, 'scrape' => [], 'isUnavailable' => false];
        }

        $scraper = ScrapeUrl::new($url)->setSendUiNotifications(false);
        $timeout = max(1, (int) config('search_offers.timeout_seconds'));
        if ($allowPending) {
            $scraper->setMaxAttempts(1)->setRequestTimeout($timeout)->setConnectTimeout($timeout);
        }
        if ($createStore) {
            if ($allowPending) {
                AutoCreateStore::createStoreFromUrl($url, $userId, $timeout);
            } else {
                AutoCreateStore::createStoreFromUrl($url, $userId);
            }
        }

        $scrape = $scraper->scrape(['variant' => $variant]);

        // The page scraped fine but the store can't find its variants. Healing the price
        // selector would not fix that, so fail closed and let the caller report it.
        if (data_get($scrape, ScrapeUrl::VARIANT_ERROR_KEY)) {
            /** @var ?Store $store */
            $store = data_get($scrape, 'store');

            return ['store' => $store, 'scrape' => $scrape, 'isUnavailable' => false];
        }

        /** @var ?Store $store */
        $store = data_get($scrape, 'store');
        $isUnavailable = self::scrapeIsUnavailable($scrape, $store);

        // AI fallback: when a normal create would fail, let the healing agent build or
        // repair the store config, then re-scrape once with the new config.
        if (! $allowPending && (! $store || (! data_get($scrape, 'price') && ! $isUnavailable))
            && ! in_array(ScrapeUrl::requestFailure($scrape), ['access_denied', 'insecure_redirect'], true)
            && AiConfigHealer::new()->healStoreForUrl($url, $store, data_get($scrape, 'body'), $userId) !== null) {
            $scrape = ScrapeUrl::new($url)->setSendUiNotifications(false)->scrape(['variant' => $variant]);
            $store = data_get($scrape, 'store');
            $isUnavailable = self::scrapeIsUnavailable($scrape, $store);
        }

        return ['store' => $store, 'scrape' => $scrape, 'isUnavailable' => $isUnavailable];
    }

    /** @return array{?Store, array<string, mixed>} */
    private function scrapePendingOffer(Product $product): array
    {
        if (Validator::make(['url' => $this->url], ['url' => [app(PublicHttpUrl::class)]])->fails()) {
            return [null, []];
        }

        $timeout = max(1, (int) config('search_offers.timeout_seconds'));
        $scraper = ScrapeUrl::new($this->url)->setMaxAttempts(1)->setSendUiNotifications(false)
            ->setConnectTimeout($timeout)->setRequestTimeout($timeout);
        if ($store = $scraper->getStore()) {
            $scrape = $scraper->scrape(['store' => $store, 'variant' => $this->getVariantFilter(), 'use_cache' => false]);

            return [$store, $this->withExaObservation($product, $store, $scrape)];
        }
        $variant = $this->getVariantFilter();
        if ($variant !== null) {
            $detector = AutoCreateStore::new($this->url, timeout: $timeout);
            $attributes = $detector->getStoreAttributes();
            if ($attributes !== null) {
                $attributes['user_id'] = $product->user_id;
                $store = $scraper->getStore() ?? (new CreateStoreAction)($attributes);

                return [$store, $this->withExaObservation($product, $store, $scraper->scrape(['store' => $store, 'variant' => $variant]))];
            }
            $offer = app(ExaOfferReader::class)->read($this->url, [
                'verification_reason' => $detector->requestFailure() ?? 'unconfirmed_product',
            ]);
            if (! self::matchesExaVariant($offer['product_identity'] ?? [], $variant)) {
                return [null, ['verification_reason' => $offer['verification_reason'] ?? 'unconfirmed_product']];
            }
        } else {
            $offer = app(SearchOfferVerifier::class)->verifyWithExa($this->url);
        }
        if (data_get($offer, 'product_identity.read_source') === 'Exa'
            && ! app(SearchOfferVerifier::class)->matchesQuery($product->discovery_query ?: $product->title,
                SearchOfferVerifier::matchTitle($offer), $offer['product_identifiers'], data_get($offer, 'product_identity.part_number'))) {
            return [null, ['verification_reason' => 'unconfirmed_product']];
        }
        $sameHost = self::normalizeHost((string) parse_url($offer['canonical_url'] ?? '', PHP_URL_HOST))
            === self::normalizeHost((string) parse_url($this->url, PHP_URL_HOST));
        $status = StockStatus::tryFrom((string) ($offer['availability'] ?? ''));
        if ($sameHost && $status?->isUnavailable()) {
            return [null, [
                'price' => $offer['price'],
                'price_currency' => $offer['price_currency'],
                ScrapeUrl::STRUCTURED_STOCK_KEY => $status->value,
            ]];
        }
        if (! $sameHost || empty($offer['strategies']) || empty($offer['price_currency'])
            || ($offer['price'] ?? 0) <= 0 || empty($offer['verified_offer'])) {
            return [null, ['verification_reason' => $offer['verification_reason'] ?? null]];
        }

        $attributes = AutoCreateStore::buildAttributes($this->url, $offer['strategies'], $product->user_id);
        data_set($attributes, 'settings.locale_settings.currency', $offer['price_currency']);
        $store = $scraper->getStore() ?? (new CreateStoreAction)($attributes);
        if (! $store || $store->currency !== $offer['price_currency']) {
            return [null, []];
        }

        $observation = [
            'price' => $offer['price'],
            'availability' => $offer['availability'],
            ScrapeUrl::STRUCTURED_STOCK_KEY => $offer['availability'],
        ];

        return [$store, $variant === null ? $observation : $observation + [
            ScrapeUrl::VARIANT_FILTER_KEY => $variant->toArray(),
            ScrapeUrl::VARIANT_KEY => ['status' => $offer['availability']],
        ]];
    }

    private function withExaObservation(Product $product, ?Store $store, array $scrape): array
    {
        $explicitStock = self::hasExplicitStockEvidence($scrape);
        if (filled($scrape['price'] ?? null) || ! empty($scrape[ScrapeUrl::NOT_FOUND_KEY])
            || ($explicitStock && self::scrapeIsUnavailable($scrape, $store))) {
            return $scrape;
        }

        $offer = app(ExaOfferReader::class)->read($this->url, [
            'verification_reason' => ScrapeUrl::requestFailure($scrape) ?? 'unconfirmed_price',
        ]);
        if (data_get($offer, 'product_identity.read_source') !== 'Exa'
            || (empty($offer['verified_offer']) && $offer['availability'] !== StockStatus::OutOfStock->value)
            || ($offer['price'] !== null && $offer['price_currency'] !== $store?->currency)
            || ! app(SearchOfferVerifier::class)->matchesQuery($product->discovery_query ?: $product->title,
                SearchOfferVerifier::matchTitle($offer), $offer['product_identifiers'], data_get($offer, 'product_identity.part_number'))) {
            return $scrape;
        }

        $observation = [
            'price' => $offer['price'], 'availability' => $offer['availability'],
            ScrapeUrl::STRUCTURED_STOCK_KEY => $offer['availability'], 'store' => $store,
        ];
        $variant = $this->getVariantFilter();
        if ($variant === null) {
            return $observation;
        }

        if (! self::matchesExaVariant($offer['product_identity'], $variant)) {
            return $scrape;
        }

        return $observation + [
            ScrapeUrl::VARIANT_FILTER_KEY => $variant->toArray(),
            ScrapeUrl::VARIANT_KEY => ['status' => $offer['availability']],
        ];
    }

    private static function matchesExaVariant(array $identity, VariantFilterDto $filter): bool
    {
        $id = $identity['variant_id'] ?? null;
        if ($filter->id !== null && $filter->id !== $id) {
            return false;
        }

        $options = array_values(array_intersect_key($identity, array_flip(['color', 'size', 'capacity'])));
        $variant = new VariantDto(implode(' / ', $options), $options, id: $id);

        return VariantMatcher::match(collect([$variant]), $filter)->isNotEmpty();
    }

    private function recordPendingUnavailable(Product $product, StockStatus $status, ?float $price, ?string $currency): ?true
    {
        return $product->withPriceHistoryLock(function (Product $product) use ($status, $price, $currency): ?true {
            $url = $product->urls()->whereKey($this->getKey())->lockForUpdate()->first();
            if (! $url || $url->url !== $this->url || $url->variantDiffers($this->variant)) {
                return null;
            }
            if ($url->store_id !== null) {
                return true;
            }

            if ($url->pending_offer_quote === null && $url->getVariantFilter() === null
                && ($observation = $url->lastResearchObservation($product->user_id))) {
                $url->applyPendingObservation($observation);
            }
            $url->applyPendingObservation([
                'availability' => $status->value, 'price' => $price, 'currency' => $currency,
                'checked_at' => now()->toIso8601String(),
            ]);
            if ($url->isDirty()) {
                $url->save();
            }
            $url->recordCheck(failed: false);
            $this->syncCheckFrom($url);
            $this->forceFill($url->only(['availability', 'pending_offer_quote', 'updated_at']))
                ->syncOriginalAttributes(['availability', 'pending_offer_quote', 'updated_at']);

            return true;
        });
    }

    /**
     * Whether a scrape shows the product as unavailable, by the same rule updatePrice()
     * uses to store it, so a URL added as unavailable is also saved as unavailable.
     *
     * @param  array<string, mixed>  $scrape
     */
    protected static function scrapeIsUnavailable(array $scrape, ?Store $store): bool
    {
        $availabilityStrategy = data_get($store, 'scrape_strategy.availability');

        return ScrapeUrl::hasStockResult($scrape, $availabilityStrategy)
            && ScrapeUrl::resolveStockStatus($scrape, $availabilityStrategy)->isUnavailable();
    }

    private static function hasExplicitStockEvidence(?array $scrape): bool
    {
        return filled(data_get($scrape, 'availability'))
            || filled(data_get($scrape, ScrapeUrl::STRUCTURED_STOCK_KEY))
            || filled(data_get($scrape, ScrapeUrl::VARIANT_KEY.'.status'));
    }

    /**
     * Whether a scrape result can update this URL's stock and price:
     *  - stale: it was scraped for a different variant than the URL tracks now, eg the
     *    variant was changed while a scheduled update was scraping.
     *  - failed: the URL tracks a variant but the result doesn't say what its stock is,
     *    eg the store lists no variants or the page couldn't be fetched.
     *  - ok: anything else, including results that don't record their variant.
     *
     * @param  array<string, mixed>|null  $scrapeResult
     */
    protected function variantScrapeState(?array $scrapeResult): string
    {
        if (! is_array($scrapeResult)) {
            return self::VARIANT_SCRAPE_OK;
        }

        $variantError = (bool) data_get($scrapeResult, ScrapeUrl::VARIANT_ERROR_KEY);

        if (! array_key_exists(ScrapeUrl::VARIANT_FILTER_KEY, $scrapeResult)) {
            return $variantError ? self::VARIANT_SCRAPE_FAILED : self::VARIANT_SCRAPE_OK;
        }

        $scrapedFor = VariantFilterDto::fromArray($scrapeResult[ScrapeUrl::VARIANT_FILTER_KEY]);

        // Read the stored variant, not this instance's: a job may have loaded the URL
        // before the variant was changed.
        $stored = $this->exists ? static::query()->whereKey($this->getKey())->value('variant') : $this->variant;
        $tracked = VariantFilterDto::fromArray(is_array($stored) ? $stored : null);

        // A result for another variant is stale, even when it is an error.
        if ($scrapedFor?->key() !== $tracked?->key()) {
            return self::VARIANT_SCRAPE_STALE;
        }

        return $variantError || ($scrapedFor && ! ScrapeUrl::hasVariantResult($scrapeResult))
            ? self::VARIANT_SCRAPE_FAILED
            : self::VARIANT_SCRAPE_OK;
    }

    /**
     * Record a price or accept a confirmed unavailable listing without a price.
     * Default standalone checks refresh both caches on success or stock changes.
     *
     * @param  int|float|string|null  $price  Null or an empty string uses the supplied result or fetches the page.
     * @param  array<string, mixed>|null  $scrapeResult  Scraped price, availability and optional store/body metadata.
     * @param  bool  $rebuildInsights  False requires a final caller rebuild, including failed prices with stock changes.
     * @return Price|Model|true|null A new/latest price, true for unavailable with no history, or null for failure.
     */
    public function updatePrice(
        int|float|string|null $price = null,
        ?array $scrapeResult = null,
        bool $rebuildInsights = true,
        ?StockAlertBatch $stockAlerts = null,
    ): Price|Model|true|null
    {
        $product = $this->product;
        if (! $product) {
            return null;
        }

        $awaitingStore = $this->store_id === null;
        $store = $this->store;
        if ($awaitingStore) {
            if (! $this->url || $price !== null || $scrapeResult !== null) {
                return null;
            }

            [$store, $scrapeResult] = $this->scrapePendingOffer($product);
            $price = data_get($scrapeResult, 'price');
            $currency = $store->currency ?? data_get($scrapeResult, 'price_currency');
            $quote = CurrencyHelper::toFloat($price, locale: $store?->locale, iso: $currency);
            $scrapeFailed = data_get($scrapeResult, ScrapeUrl::SCRAPE_FAILED_KEY) || data_get($scrapeResult, ScrapeUrl::VARIANT_ERROR_KEY);
            if (! $scrapeFailed && self::scrapeIsUnavailable($scrapeResult, $store)) {
                $status = ScrapeUrl::resolveStockStatus($scrapeResult, $store?->scrape_strategy->availability);

                return $this->recordPendingUnavailable($product, $status, $quote, $currency);
            }
            if (! $store || $scrapeFailed || ($quote ?? 0) <= 0) {
                $this->recordCheck(failed: true, reason: CheckFailureReason::tryFrom(ScrapeUrl::requestFailure($scrapeResult) ?? ($scrapeResult['verification_reason'] ?? '')));

                return null;
            }
            $price = ($quote ?? 0) > 0 ? $quote : null;
        }

        $needsPrice = is_null($price) || $price === '';

        // Scraping and optional AI requests happen before taking database locks.
        if ($needsPrice) {
            $scrapeResult = $scrapeResult ?? $this->scrape();
            if (! $awaitingStore) {
                $scrapeResult = $this->withExaObservation($product, $store, $scrapeResult ?? []);
            }
        }

        $variantState = $this->variantScrapeState($scrapeResult);

        // A tracked variant that can't be resolved fails closed: no price, no stock change
        // and no alerts. Healing is skipped because the price selector isn't the problem.
        if ($variantState === self::VARIANT_SCRAPE_FAILED) {
            // A standalone check refreshes the cache, so "checked X ago" moves on.
            $failure = CheckFailureReason::tryFrom(ScrapeUrl::requestFailure($scrapeResult ?? []) ?? '');
            if ($this->recordCheck(failed: true, reason: $failure) || $rebuildInsights) {
                $this->product?->updatePriceCache();
            }

            return null;
        }

        // The variant changed while this was being scraped. The change already saved the
        // new variant's stock and price, so keep them rather than write the old one's.
        if ($variantState === self::VARIANT_SCRAPE_STALE) {
            return $this->prices()->latest('id')->first();
        }

        if ($needsPrice && ! $awaitingStore && ! in_array(ScrapeUrl::requestFailure($scrapeResult), ['access_denied', 'insecure_redirect'], true)) {
            $scrapeResult = AiConfigHealer::new()->heal($this, $scrapeResult);
            $scrapeResult = AiScrapeEnhancer::new()->enhance($this, $scrapeResult);
            $price = data_get($scrapeResult, 'price');
            $store = $this->store;
        }

        $missingPrice = is_null($price) || $price === '';
        $priceFloat = $missingPrice ? null : CurrencyHelper::toFloat($price, locale: $store?->locale, iso: $store?->currency);
        $failureReason = CheckFailureReason::tryFrom(ScrapeUrl::requestFailure($scrapeResult ?? []) ?? '');

        return $product->withPriceHistoryLock(function (Product $product) use ($scrapeResult, $missingPrice, $priceFloat, $rebuildInsights, $awaitingStore, $store, $failureReason, $stockAlerts): Price|Model|true|null {
            /** @var ?Url $url */
            $url = $this->newQuery()->whereKey($this->getKey())->where('product_id', $product->getKey())->lockForUpdate()->first();
            if (! $url || $url->url !== $this->url || $url->variantDiffers($this->variant)) {
                return null;
            }
            if ($awaitingStore) {
                if ($url->store_id !== null) {
                    return $url->prices()->latest('id')->first() ?? true;
                }

                $previousAvailability = $url->getAvailabilityStatus();
                if ($previousAvailability === null && $url->getVariantFilter() === null) {
                    $previousAvailability = StockStatus::tryFrom((string) data_get($url->lastResearchObservation($product->user_id), 'availability'));
                }
                if ($previousAvailability?->isUnavailable() || $url->pending_offer_quote !== null) {
                    if (! self::hasExplicitStockEvidence($scrapeResult)) {
                        $url->recordCheck(failed: true);
                        $this->syncCheckFrom($url);

                        return null;
                    }
                    $url->availability = $previousAvailability;
                }
                $url->pending_offer_quote = null;
                $url->store()->associate($store)->save();
                $this->store()->associate($store);
                $this->forceFill(['pending_offer_quote' => null])->syncOriginalAttributes(['store_id', 'pending_offer_quote']);
            }

            $stockStatus = null;
            $availabilityChanged = false;
            $availabilityStrategy = data_get($url->store, 'scrape_strategy.availability');

            // A failed scrape, eg a page that couldn't be fetched, leaves the stock as it
            // was rather than reading as in stock.
            if ($scrapeResult && ScrapeUrl::hasStockResult($scrapeResult, $availabilityStrategy)) {
                $stockStatus = ScrapeUrl::resolveStockStatus($scrapeResult, $availabilityStrategy);
                $previousAvailability = $url->getAvailabilityStatus();
                if ($url->notify_when_available && $previousAvailability?->isUnavailable()
                    && $stockStatus === StockStatus::InStock && ! self::hasExplicitStockEvidence($scrapeResult)) {
                    $stockStatus = $previousAvailability;
                }
                $availability = $stockStatus->isUnavailable() ? $stockStatus : null;
                $availabilityChanged = $previousAvailability !== $availability;

                if ($availabilityChanged) {
                    $url->availability = $availability;
                    $url->save();
                    AvailabilityChangedEvent::dispatch($url, $previousAvailability, $availability, $stockAlerts);
                    $this->forceFill($url->only(['availability', 'updated_at']))->syncOriginalAttributes(['availability', 'updated_at']);
                }
            }

            if ($priceFloat === null) {
                $unavailableWithoutPrice = $missingPrice && $stockStatus?->isUnavailable();
                $checkChanged = $url->recordCheck(failed: ! $unavailableWithoutPrice, reason: $unavailableWithoutPrice ? null : $failureReason);
                $this->syncCheckFrom($url);

                if ($availabilityChanged || ($unavailableWithoutPrice && $rebuildInsights)) {
                    $product->updatePriceCache();
                    if ($rebuildInsights) {
                        $product->updateInsightsCache();
                    }
                } elseif ($checkChanged || $rebuildInsights) {
                    // A standalone check refreshes the cache, so "checked X ago" moves on.
                    // A product-wide refresh rebuilds it at the end.
                    $product->updatePriceCache();
                }

                // An unavailable listing without a price is not a failed scrape.
                return $unavailableWithoutPrice
                    ? ($url->prices()->latest('id')->first() ?? true)
                    : null;
            }

            $priceFactor = $url->price_factor ?: 1;

            // The price saved is the price the user pays, so alerts, history and insights
            // all use it. The page price is kept beside it. The URL and its store are read
            // again under the lock: a scrape takes seconds, and the store's price
            // adjustments may have changed meanwhile.
            $adjusted = $url->store?->adjustPrice($priceFloat, $url->getPageShipping($scrapeResult), (bool) $url->ignore_shipping);
            $finalPrice = $adjusted->total ?? $priceFloat;

            // A price outside the product's price range is treated as a bad scrape.
            // No price is saved, so averages, alerts and the tracker never see it.
            $outsideRange = $product->priceOutsideRange($finalPrice, $url->store?->currency);
            if ($outsideRange) {
                $checkChanged = $url->recordCheck(failed: true, reason: $outsideRange);
                $this->syncCheckFrom($url);

                // @phpstan-ignore-next-line - withContext is valid.
                Log::channel('db')->withContext(['url' => $url->url])->warning(
                    'Cena poza zakresem produktu; nie zapisano ceny',
                    ['price' => $finalPrice, 'currency' => $url->store?->currency,
                        'below' => $product->ignore_price_below, 'above' => $product->ignore_price_above, 'range_currency' => $product->priceRangeCurrency()],
                );

                if ($availabilityChanged || $checkChanged || $rebuildInsights) {
                    $product->updatePriceCache();
                }
                if ($availabilityChanged && $rebuildInsights) {
                    $product->updateInsightsCache();
                }

                return null;
            }

            // Record the check before the price: a new price rebuilds the price cache.
            $url->recordCheck(failed: false);
            $this->syncCheckFrom($url);

            $record = $url->prices()->create([
                'price' => $finalPrice,
                'scraped_price' => $priceFloat,
                'unit_price' => $finalPrice / $priceFactor,
                'price_factor' => $priceFactor,
                'price_adjustments' => $adjusted?->toStorageArray(),
                'store_id' => $url->store_id,
            ]);
            // Product-wide refreshes defer this expensive calculation until all
            // listings are checked. A standalone URL check must update readers
            // that consume the materialized insights cache directly.
            if ($rebuildInsights) {
                $product->updateInsightsCache();
            }

            return $record;
        });
    }

    /**
     * Save when this listing was checked, if the check failed, and why. It writes
     * the columns directly, so no model events fire and updated_at stays the same.
     * Returns true when the failed state or the reason changed.
     */
    protected function recordCheck(bool $failed, ?CheckFailureReason $reason = null): bool
    {
        if (! $this->exists) {
            return false;
        }

        $changed = $this->last_check_failed !== $failed || $this->last_check_reason !== $reason;

        $checkedAt = now();
        $updated = static::query()->whereKey($this->getKey())
            ->when($this->store_id === null, fn ($query) => $query->whereNull('store_id')->where('url', $this->url))
            ->toBase()->update([
                'last_checked_at' => $checkedAt,
                'last_check_failed' => $failed,
                'last_check_reason' => $reason?->value,
            ]);
        if (! $updated && $this->store_id === null) {
            return false;
        }

        $values = ['last_checked_at' => $checkedAt, 'last_check_failed' => $failed, 'last_check_reason' => $reason];
        $this->forceFill($values)->syncOriginalAttributes(array_keys($values));

        return $changed;
    }

    /**
     * Copy the check result from the locked copy of this listing.
     */
    protected function syncCheckFrom(self $url): void
    {
        if ($url === $this) {
            return;
        }

        $this->forceFill($url->only(['last_checked_at', 'last_check_failed', 'last_check_reason']))
            ->syncOriginalAttributes(['last_checked_at', 'last_check_failed', 'last_check_reason']);
    }

    /**
     * The shipping the store's shipping strategy read from the page. Null when the store
     * has no shipping strategy or there is no scrape to read, and when the strategy found
     * nothing: the flat shipping fee is used instead, with a warning in the log unless
     * this listing ignores shipping. Read even then, so it can be counted again later.
     *
     * @param  array<string, mixed>|null  $scrapeResult
     */
    protected function getPageShipping(?array $scrapeResult): ?float
    {
        $store = $this->store;

        if ($scrapeResult === null || ! $store?->hasShippingStrategy()) {
            return null;
        }

        $scraped = data_get($scrapeResult, 'shipping');
        $shipping = PriceAdjustmentsDto::parseShipping(is_scalar($scraped) ? (string) $scraped : null, $store->locale, $store->currency);

        if ($shipping === null && ! $this->ignore_shipping) {
            // @phpstan-ignore-next-line - withContext is valid.
            Log::channel('db')->withContext(['url' => $this->url])->warning(
                'Nie znaleziono kosztu dostawy na stronie; użyto stałej opłaty',
                ['store_id' => $store->getKey(), 'scraped_shipping' => $scraped],
            );
        }

        return $shipping;
    }

    /**
     * Recalculate this listing's saved prices with their store's price adjustments and
     * this listing's "ignore shipping", from a date or from the start. Each price uses its
     * own store: a listing whose URL moved to another store keeps the earlier store's
     * prices. Returns how many prices were recalculated.
     */
    public function recalculatePrices(?CarbonInterface $since = null): int
    {
        $storeIds = $this->prices()
            ->reorder()
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->distinct()
            ->pluck('store_id')
            ->all();

        // The same locks as a store's batches, so the two never interleave.
        return Store::withPriceLocks($storeIds, fn (): int => $this->recalculatePricesNow($since));
    }

    protected function recalculatePricesNow(?CarbonInterface $since): int
    {
        $count = 0;

        $this->prices()
            ->reorder()
            ->with('store')
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->chunkById(1000, function (Collection $prices) use (&$count): void {
                /** @var Collection<int, Price> $prices */
                $count += Price::saveRecalculated(
                    $prices,
                    fn (Price $price): ?Store => $price->store ?? $this->store,
                    fn (): bool => (bool) $this->ignore_shipping,
                );
            });

        $this->product?->updatePriceCache();
        $this->product?->updateInsightsCache();

        return $count;
    }

    /**
     * Persist an optional factor and rescale history under the product lock.
     * Null uses the database's factor, not unsaved attributes on this instance.
     */
    public function syncStoredPricesForCurrentFactor(?float $factor = null): void
    {
        $this->product?->withPriceHistoryLock(function (Product $product) use ($factor): void {
            /** @var Url $url */
            $url = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            if ($factor !== null) {
                $url->update(['price_factor' => $factor]);
                $this->forceFill(['price_factor' => $factor])->syncOriginalAttribute('price_factor');
            }
            $priceFactor = $url->price_factor ?: 1;

            $url->prices()->each(function ($price) use ($priceFactor): void {
                /** @var Price $price */
                $price->forceFill([
                    'unit_price' => $price->price / $priceFactor,
                    'price_factor' => $priceFactor,
                ])->saveQuietly();
            });

            $product->updatePriceCache();
            $product->updateInsightsCache();
        });
    }

    /**
     * Get the last price the user was notified for.
     */
    public function lastNotifiedPrice(): Price|Model|null
    {
        return $this->prices()
            ->orderBy('created_at')
            ->where('notified', true)
            ->first();
    }

    /**
     * The price recorded for this URL before the given price.
     */
    public function previousPrice(Price $price): ?Price
    {
        /** @var ?Price */
        return $this->prices()
            ->reorder('id', 'desc')
            ->where('id', '<', $price->getKey())
            ->first();
    }

    /**
     * Only notify if the price has changed.
     */
    public function shouldNotifyOnPrice(Price $price): bool
    {
        if ($price->exists && $price->fresh()?->notified) {
            return false;
        }

        return $this->hasObservedPriceChange($price);
    }

    /** Initial readings and unchanged synchronizations establish/update history only. */
    public function hasObservedPriceChange(Price $price): bool
    {
        $previous = $this->previousPrice($price);
        if (! $previous) {
            return false;
        }

        // Store configuration recalculation is not a change observed at the shop.
        if ($previous->scraped_price !== null && $price->scraped_price !== null
            && round((float) $previous->scraped_price, 2) === round((float) $price->scraped_price, 2)
            && $previous->getPageShipping() === $price->getPageShipping()) {
            return false;
        }

        return round((float) $previous->price, 2) !== round((float) $price->price, 2);
    }
}
