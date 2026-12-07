<?php

namespace App\Models;

use App\Services\Helpers\IntegrationHelper;
use App\Services\OfferUrl;
use App\Services\ScrapeUrl;
use App\Services\SearchService;
use App\Services\SearchOfferVerifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * @property string $url
 * @property ?float $price
 * @property array $strategies
 * @property ?Store $store
 * @property array<string, string>|null $product_identity
 */
class UrlResearch extends Model
{
    use HasFactory;
    use Prunable;

    /** @return Collection<string, self> */
    public static function observationsFor(?int $userId, array $urls): Collection
    {
        $urls = array_values(array_filter(array_map(OfferUrl::normalize(...), $urls)));
        if ($userId === null || $urls === []) {
            return collect();
        }

        return static::query()->where('user_id', $userId)->whereIn('url', $urls)
            ->where('verification_version', SearchOfferVerifier::VERSION)
            ->whereIn('verification_reason', ['unavailable', 'unknown_availability'])
            ->whereNotNull('verified_at')
            ->oldest('verified_at')->get(['url', 'price', 'price_currency', 'availability', 'verified_at'])
            ->keyBy('url');
    }

    public function offerObservation(): array
    {
        return [
            'price' => $this->price,
            'currency' => $this->price_currency,
            'availability' => $this->availability,
            'checked_at' => $this->verified_at?->toIso8601String(),
        ];
    }

    public const int DEFAULT_PRUNE_DAYS = 30;

    protected $guarded = [];

    protected $casts = [
        'url' => 'string',
        'price' => 'float',
        'strategies' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'verified_offer' => 'boolean',
        'verified_at' => 'datetime',
        'verification_version' => 'integer',
        'product_identifiers' => 'array',
        'product_identity' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $research): void {
            if (! array_key_exists('user_id', $research->getAttributes())) { $research->user_id = auth()->id(); }
        });
    }

    /**
     * Prune search results older than 1 month.
     */
    public function prunable(): Builder
    {
        $settings = IntegrationHelper::getSearchSettings();
        $days = data_get($settings, 'prune_days', self::DEFAULT_PRUNE_DAYS);

        return static::where('created_at', '<=', now()->subDays($days));
    }

    /***************************************************
     * Relationships.
     **************************************************/

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function scopeSearchQuery(Builder $query, ?string $searchQuery, ?ProductSource $productSource = null, ?Product $product = null): Builder
    {
        $query->where('user_id', auth()->id());
        if (empty($searchQuery)) {
            return $query->whereRaw('1 = 0'); // Return no results
        }

        // Rendering a table must not start another search or omit a discovery provider.
        $service = SearchService::new($searchQuery)->setQuiet(true)->setProductSource($productSource)->forAdditionalStores($product);

        $urls = $service->getCachedResultUrls();

        $urls = array_values(array_filter($urls, fn ($url) => is_string($url) && app(SearchOfferVerifier::class)->permitsUrl($url)));
        // An account's verification rows are shared across its queries. A later scrape can change
        // a variant/title at the same URL, so re-check query identity on display.
        $ids = static::query()->where('user_id', auth()->id())->whereIn('url', $urls)->verifiedAvailable()
            ->get(['id', 'title', 'url', 'product_identifiers', 'product_identity'])
            ->filter(fn (self $row): bool => $service->matchesIdentity(SearchOfferVerifier::matchTitle($row->only(['title', 'product_identity'])), $row->product_identifiers ?? [], data_get($row->product_identity, 'part_number'))
                && $service->preferences()->allowsResult((string) $row->title, $row->url))
            ->modelKeys();

        return $query->whereKey($ids)->verifiedAvailable();
    }

    public function scopeVerifiedAvailable(Builder $query): Builder
    {
        return $query->where('verified_offer', true)
            ->where('verification_version', SearchOfferVerifier::VERSION)
            ->where('availability', 'in_stock')
            ->where('verified_at', '>', now()->subSeconds(max(1, (int) config('search_offers.verification_ttl_seconds'))));
    }

    public function scopeSetFilters(Builder $query, array $filters): Builder
    {
        $min = $filters['min_price'] ?? 0;
        $max = $filters['max_price'] ?? null;

        if ($min) {
            $query->where('price', '>=', $min);
        }

        if (! empty($max)) {
            $query->where('price', '<=', $max);
        }

        return $query;
    }

    public function setImageAttribute(?string $value): void
    {
        $this->attributes['image'] = ScrapeUrl::preSaveMaxLength($value);
    }

    public function setUrlAttribute(?string $value): void
    {
        $this->attributes['url'] = ScrapeUrl::preSaveMaxLength($value);
    }
}
