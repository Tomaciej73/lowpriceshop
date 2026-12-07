<?php

namespace App\Services;

use App\Actions\CreateStoreAction;
use App\Dto\PriceCacheDto;
use App\Enums\Statuses;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Notifications\LowerOfferNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Periodic discovery supplements tracked store URLs; it never replaces them. */
class ProductOfferMonitor
{
    public static function interval(Product $product): int
    {
        return max(1, (int) config('product_discovery.minimum_interval_seconds'),
            (int) ($product->refresh_interval ?: SearchPreferences::forUser($product->user_id)->get('monitoring_interval')));
    }

    public function run(Product $product, bool $force = false): array
    {
        if (! config('product_discovery.enabled') || ! $product->auto_discovery_enabled || $product->paused
            || $product->status !== Statuses::Published || ! $product->user?->hasVerifiedEmail()
            || (! $force && $product->next_discovery_at?->isFuture())) {
            return ['status' => 'skipped'];
        }
        $lock = Cache::lock('product-offers:'.$product->id, max(1, (int) config('product_discovery.timeout_seconds')) + 60);
        if (! $lock->get()) { return ['status' => 'already_running']; }
        try {
            $preferences = SearchPreferences::forUser($product->user_id);
            $hadTrackedUrls = $product->urls()->exists();
            $beforePrices = $product->getPriceCache();
            $beforeBest = PriceCacheDto::verdictCurrency($beforePrices) !== null ? $product->cheapestInStockListing() : null;
            $addedUrlIds = [];
            $query = trim($product->discovery_query ?: $product->title);
            $product->forceFill(['last_discovery_status' => 'running', 'next_discovery_at' => now()->addSeconds(self::interval($product))])->saveQuietly();
            $context = ['product_id' => $product->id, 'actor_id' => $product->user_id];
            logger()->info('Rozpoczęto automatyczne wyszukiwanie ofert produktu „'.$product->title.'”.', $context + ['event' => 'product.discovery.started']);
            $search = SearchService::new()->forUser($product->user_id)->usingPreferences($preferences)
                ->forAdditionalStores($product)
                ->withMaxPricedResults(max(1, (int) config('product_discovery.max_candidates')))
                ->withCandidateLimit(max(1, (int) config('product_discovery.max_candidates')))->build($query);
            $summary = ['verified' => $search->getResults()->count(), 'added' => 0, 'tracked' => 0, 'skipped' => 0,
                'providers' => $search->providerDiagnostics];
            if (! $this->isCurrent($product, $query, $preferences->fingerprint())) { return $summary + ['status' => 'superseded']; }
            $ignored = collect($product->ignored_urls ?? [])->filter(fn ($url) => is_string($url))->map(Url::normalizeForMatch(...))->all();
            foreach ($search->getResults() as $candidate) {
                if (! $this->isCurrent($product, $query, $preferences->fingerprint())) {
                    return $summary + ['status' => 'superseded'];
                }
                $url = (string) ($candidate['url'] ?? '');
                $normalized = Url::normalizeForMatch($url);
                if ($normalized === '' || in_array($normalized, $ignored, true)) { $summary['skipped']++; continue; }
                if ($product->urls()->where('url_normalized', $normalized)->exists()) { $summary['tracked']++; continue; }
                if ($summary['added'] >= max(1, (int) config('product_discovery.max_new_offers'))) { break; }
                try {
                    // Revalidate after the whole result batch: early candidates may
                    // have changed while other stores were being inspected.
                    $offer = app(SearchOfferVerifier::class)->verifyWithExa($url);
                    if (empty($offer['verified_offer']) || ! $preferences->allowsResult((string) ($offer['title'] ?? ''), $url)
                        || ! $search->matchesIdentity(SearchOfferVerifier::matchTitle($offer), $offer['product_identifiers'] ?? [], data_get($offer, 'product_identity.part_number'))) {
                        $summary['skipped']++; continue;
                    }
                    if (! $this->isCurrent($product, $query, $preferences->fingerprint())) { return $summary + ['status' => 'superseded']; }
                    $currentIgnored = collect($product->fresh()?->ignored_urls ?? [])->filter(fn ($url) => is_string($url))->map(Url::normalizeForMatch(...))->all();
                    if (in_array($normalized, $currentIgnored, true)) { $summary['skipped']++; continue; }
                    $store = Store::query()->domainFilter((string) parse_url($url, PHP_URL_HOST))->first();
                    if ($store && $store->currency !== $offer['price_currency']) {
                        $summary['skipped']++;
                        logger()->warning('Pominięto ofertę: waluta strony nie zgadza się z konfiguracją sklepu.',
                            $context + ['event' => 'product.discovery.currency_mismatch', 'store_id' => $store->id]);
                        continue;
                    }
                    if (! $store) {
                        $attributes = AutoCreateStore::buildAttributes($url, $offer['strategies'], $product->user_id);
                        data_set($attributes, 'settings.locale_settings.currency', $offer['price_currency']);
                        $store = (new CreateStoreAction)($attributes);
                        if (! $store) { $summary['skipped']++; continue; }
                    }
                    // Persist the freshly verified response itself. A further generic
                    // scrape could use an older cache or a different product variant.
                    $addedId = DB::transaction(function () use ($product, $query, $url, $normalized, $store, $offer, $preferences): ?int {
                        $current = Product::query()->lockForUpdate()->find($product->id);
                        if (! $current || $current->paused || ! $current->auto_discovery_enabled || $current->status !== Statuses::Published
                            || trim($current->discovery_query ?: $current->title) !== $query
                            || $current->refresh_interval !== $product->refresh_interval || $current->user_id !== $product->user_id
                            || SearchPreferences::forUser($current->user_id)->fingerprint() !== $preferences->fingerprint()
                            || $current->urls()->where('url_normalized', $normalized)->exists()
                            || collect($current->ignored_urls ?? [])->filter(fn ($url) => is_string($url))->map(Url::normalizeForMatch(...))->contains($normalized)) {
                            return null;
                        }
                        $tracked = $current->urls()->create(['url' => $url, 'store_id' => $store->id, 'price_factor' => 1]);
                        $tracked->updatePrice($offer['price'], ['price' => $offer['price'], 'availability' => $offer['availability'],
                            'body' => $offer['html'] ?? '', 'store' => $store]);
                        return (int) $tracked->id;
                    });
                    if ($addedId !== null) {
                        $summary['added']++;
                        $addedUrlIds[] = $addedId;
                        if (! $product->image && filled($offer['image'] ?? null)) {
                            $product->forceFill(['image' => $offer['image']])->saveQuietly();
                        }
                    } else { $summary['skipped']++; }
                } catch (Throwable $error) {
                    $summary['skipped']++;
                    logger()->warning('Nie dołączono automatycznie znalezionej oferty produktu.', $context + ['event' => 'product.discovery.offer_failed', 'error_type' => $error::class]);
                }
            }
            $limited = $search->hasProviderFailure() || collect($summary['providers'])->contains(fn ($provider) => ($provider['status'] ?? 'ok') !== 'ok');
            $status = $summary['verified'] > 0 ? ($limited ? 'partial' : 'completed') : ($limited ? 'provider_unavailable' : 'no_offers');
            if (! $this->isCurrent($product, $query, $preferences->fingerprint())) { return $summary + ['status' => 'superseded']; }
            $summary['alert_sent'] = $this->notifyNewBestOffer($product, $query, $beforeBest, $addedUrlIds);
            $product->forceFill(['last_discovery_at' => now(), 'last_discovery_status' => $status, 'discovery_summary' => $summary,
                'next_discovery_at' => now()->addSeconds(self::interval($product))])->saveQuietly();
            if (! $hadTrackedUrls && $summary['added'] > 0) {
                $product->scheduleNextCheck();
            }
            logger()->info('Zakończono automatyczne wyszukiwanie ofert produktu. Zweryfikowane: '.$summary['verified'].', dodane: '.$summary['added'].', już śledzone: '.$summary['tracked'].'.',
                $context + ['event' => 'product.discovery.completed', 'outcome' => $status, 'summary' => $summary]);
            return $summary + ['status' => $status];
        } finally { $lock->release(); }
    }

    protected function isCurrent(Product $product, string $query, ?string $preferencesFingerprint = null): bool
    {
        $current = $product->fresh();
        return $current && ($preferencesFingerprint === null || SearchPreferences::forUser($current->user_id)->fingerprint() === $preferencesFingerprint) && ! $current->paused && $current->auto_discovery_enabled && $current->status === Statuses::Published
            && $current->refresh_interval === $product->refresh_interval && $current->user_id === $product->user_id
            && trim($current->discovery_query ?: $current->title) === $query;
    }

    protected function notifyNewBestOffer(Product $product, string $query, ?PriceCacheDto $before, array $addedUrlIds): bool
    {
        if (! $before || $addedUrlIds === []) {
            return false;
        }
        try {
            $alert = $product->withPriceHistoryLock(function (Product $current) use ($product, $query, $before, $addedUrlIds): ?array {
                if ($current->paused || ! $current->auto_discovery_enabled || $current->status !== Statuses::Published
                    || $current->refresh_interval !== $product->refresh_interval || $current->user_id !== $product->user_id
                    || trim($current->discovery_query ?: $current->title) !== $query || ! $current->user?->hasVerifiedEmail()
                    || PriceCacheDto::verdictCurrency($current->getPriceCache()) === null) {
                    return null;
                }
                $best = $current->cheapestInStockListing();
                if (! $best || ! in_array($best->getUrlId(), $addedUrlIds, true)
                    || $best->getCurrency() !== $before->getCurrency()
                    || round($best->getPrice(), 2) >= round($before->getPrice(), 2)) {
                    return null;
                }
                $url = $current->urls()->find($best->getUrlId());
                $price = $url?->prices()->latest('id')->first();
                if (! $price || $price->notified || (! $current->notify_on_change && ! $current->shouldNotifyOnPrice($price))) {
                    return null;
                }
                return [$current->user, $url, $price];
            });
            if ($alert === null || ! $this->isCurrent($product, $query)) {
                return false;
            }
            // External delivery must stay outside the transaction, which may be retried.
            [$user, $url, $price] = $alert;
            $previousBest = $user->primary_currency === null
                ? $before->getPriceFormatted()
                : $before->displayPrice($user, unit: false)->text();
            $user->notify(new LowerOfferNotification($url, $price, $previousBest, (string) $before->getStoreName()));
            $price->update(['notified' => true]);
            logger()->info('Wysłano powiadomienie o nowej, tańszej ofercie produktu.', [
                'event' => 'product.discovery.cheaper_offer', 'product_id' => $product->id, 'url_id' => $url->id,
            ]);
            return true;
        } catch (Throwable $error) {
            logger()->error('Nie udało się wysłać powiadomienia o tańszej ofercie.', [
                'event' => 'product.discovery.notification_failed', 'product_id' => $product->id, 'error_type' => $error::class,
            ]);
            return false;
        }
    }

    public static function statusLabel(?string $status): string
    {
        return __(match ($status) {
            'running' => 'Searching for new offers', 'completed' => 'Search completed',
            'partial' => 'Search completed with provider limitations',
            'provider_unavailable' => 'Search providers require attention',
            'no_offers' => 'No new verified offers found', 'failed' => 'Search could not be completed',
            default => 'Waiting for the first automatic search',
        });
    }
}
