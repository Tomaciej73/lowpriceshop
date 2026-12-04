<?php

namespace App\Services;

use App\Enums\ScraperStrategyType;
use App\Enums\StockStatus;
use App\Models\Store;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Scrapers\Utf8WebScraperHttp;
use Illuminate\Support\Str;
use Jez500\WebScraperForLaravel\Facades\WebScraper;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Intl\Currencies;

/** A number in arbitrary HTML is not evidence of a purchasable product. */
class SearchOfferVerifier
{
    public const int VERSION = 1;

    public function permitsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        return $host !== 'localhost' && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.local')
            && (! filter_var($host, FILTER_VALIDATE_IP)
                || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
    }

    /** Fetch fresh HTML, retaining the existing SSRF guards and store-specific rules. */
    public function verifyUrl(string $url): array
    {
        if (! $this->permitsUrl($url)) {
            return $this->rejected('excluded_url');
        }
        $timeout = max(1, (int) config('search_offers.timeout_seconds'));
        $store = Store::query()->domainFilter((string) parse_url($url, PHP_URL_HOST))->first();
        $scraped = [];
        if ($store) {
            $scraped = ScrapeUrl::new($url)->setMaxAttempts(1)->setLogErrors(false)
                ->setSendUiNotifications(false)->setConnectTimeout($timeout)->setRequestTimeout($timeout)
                ->scrape(['use_cache' => false]);
            if (! empty($scraped['errors']) || ! empty($scraped[ScrapeUrl::SCRAPE_FAILED_KEY])
                || ! empty($scraped[ScrapeUrl::NOT_FOUND_KEY])) {
                return $this->rejected('fetch_failed');
            }
            $html = $scraped['body'] ?? '';
        } else {
            $page = WebScraper::http()->from($url)->setUseCache(false)
                ->setConnectTimeout($timeout)->setRequestTimeout($timeout)->get();
            if ($page->getErrors() || ($page instanceof Utf8WebScraperHttp && $page->getResponseStatus() >= 400)) {
                return $this->rejected('fetch_failed');
            }
            $html = $page->getBody();
        }
        return $this->inspect($url, $html, $store, $scraped);
    }

    /** Pure inspection, also used with offline regression fixtures. */
    public function inspect(string $url, string $html, ?Store $store = null, array $scraped = []): array
    {
        $base = $this->rejected('unconfirmed_product') + ['html' => $html];
        if (! $this->permitsUrl($url) || trim($html) === '') {
            return array_replace($base, ['verification_reason' => 'excluded_or_empty']);
        }
        $dom = new Crawler($html);
        $nodes = [];
        foreach ($dom->filter('script[type="application/ld+json"]') as $script) {
            $this->collectNodes(json_decode($script->textContent, true), $nodes);
        }
        if (array_filter($nodes, fn ($node) => $this->hasType($node, ['Article', 'BlogPosting', 'NewsArticle', 'DiscussionForumPosting', 'QAPage', 'CollectionPage', 'SearchResultsPage', 'ItemList']))) {
            return array_replace($base, ['verification_reason' => 'non_offer_page']);
        }
        $products = array_values(array_filter($nodes, fn ($node) => $this->hasType($node, ['Product'])));
        if (count($products) > 1 && ! $store) {
            return array_replace($base, ['verification_reason' => 'ambiguous_product']);
        }
        $product = $this->primaryProduct($products, $url, $dom);
        $offer = $this->offer($product['offers'] ?? [], $nodes);
        if ($product && ! empty($product['offers']) && ! $offer) {
            return array_replace($base, ['verification_reason' => 'aggregate_or_multiple_offers']);
        }

        // A missing stock value must stay unknown. StockStatus's legacy default
        // InStock is useful for tracking, but is not proof for discovery results.
        $availability = $offer['availability'] ?? null;
        $price = $offer['price'] ?? data_get($offer, 'priceSpecification.price');
        $currency = $offer['priceCurrency'] ?? data_get($offer, 'priceSpecification.priceCurrency');
        $title = $product['name'] ?? null;
        $strategies = [];
        if ($product && $offer) {
            $strategies = collect(['title', 'price', 'image', 'availability'])->mapWithKeys(fn ($key) => [$key => ['type' => ScraperStrategyType::SchemaOrg->value, 'value' => null]])->all();
        } elseif ($store && ! empty($scraped['title']) && ! empty($scraped['price'])) {
            $title = $scraped['title'];
            $price = $scraped['price'];
            $currency = $store->currency;
            $availability = $scraped['availability'] ?? null;
            $strategies = $store->scrape_strategy->toArray();
        } elseif ($dom->filter('[itemscope][itemtype$="/Product"]')->count() === 1) {
            $title = SchemaOrgService::parseMicrodata($html, 'title');
            $price = SchemaOrgService::parseMicrodata($html, 'price');
            $currency = SchemaOrgService::parseMicrodata($html, 'price_currency');
            $availability = SchemaOrgService::parseMicrodata($html, 'availability');
            $strategies = collect(['title', 'price', 'image', 'availability'])->mapWithKeys(fn ($key) => [$key => ['type' => 'schema_org', 'value' => null]])->all();
        }
        $currency = is_string($currency) ? strtoupper(trim($currency)) : '';
        $price = is_scalar($price) ? CurrencyHelper::toFloat($price, locale: $store?->locale, iso: $currency ?: null) : null;
        $base = array_replace($base, [
            'title' => is_string($title) ? trim($title) : null,
            'price' => $price, 'price_currency' => $currency ?: null,
            'strategies' => $strategies, 'store_id' => $store?->id,
            'image' => $this->image($product['image'] ?? $scraped['image'] ?? null),
            'product_identifiers' => array_values(array_filter(array_map(
                fn ($key) => is_scalar($product[$key] ?? null) ? trim((string) $product[$key]) : null,
                ['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'],
            ))),
        ]);
        if (empty($base['title']) || $price === null || $price <= 0 || ! Currencies::exists($currency)) {
            return array_replace($base, ['verification_reason' => 'unconfirmed_price']);
        }
        if (! is_string($availability) || trim($availability) === '') {
            return array_replace($base, ['verification_reason' => 'unknown_availability']);
        }
        $status = $product && $offer
            ? StockStatus::fromSchemaOrgAvailability($availability)
            : ($store ? StockStatus::resolveAvailability($availability, $store->scrape_strategy->availability) : StockStatus::fromSchemaOrgAvailability($availability));
        // Explicit unavailable messages near the main purchase controls override
        // stale InStock metadata. Text from recommendations/footer is not scanned.
        $unavailable = $dom->filter('[itemprop="availability"], #product-availability, .product-availability, [data-stock-status]');
        foreach ($unavailable as $node) {
            $text = Str::lower(trim($node->textContent.' '.$node->getAttribute('content').' '.$node->getAttribute('data-stock-status')));
            if (preg_match('/niedost[eę]pn|brak\s+(?:na\s+stanie|w\s+magazynie)|out[ -]of[ -]stock|sold[ -]out|discontinued/u', $text)) {
                $status = StockStatus::OutOfStock;
            }
        }
        return array_replace($base, [
            'verified_offer' => $status === StockStatus::InStock,
            'availability' => $status->value,
            'verification_reason' => $status === StockStatus::InStock ? 'confirmed' : 'unavailable',
        ]);
    }

    public function matchesQuery(string $query, string $title, array $identifiers = []): bool
    {
        if (preg_match('/^\d{8}$|^\d{12,14}$/', trim($query))) {
            return in_array(trim($query), $identifiers, true);
        }
        // Model suffixes commonly omit a space (3Lite, 16Pro). They still
        // describe the same variant as "3 Lite" or "16 Pro".
        $normalize = static fn (string $text): string => Str::lower(preg_replace('/(?<=\d)(?=[a-zA-Z])|(?<=[a-zA-Z])(?=\d)/', ' ', Str::ascii($text)));
        $query = $normalize($query);
        $title = $normalize($title);
        foreach ([['bialy', 'biala', 'biale', 'white'], ['czarny', 'czarna', 'czarne', 'black'],
            ['szary', 'szara', 'grey', 'gray'], ['niebieski', 'niebieska', 'blue'], ['czerwony', 'czerwona', 'red'],
            ['zielony', 'zielona', 'green'], ['srebrny', 'srebrna', 'silver'], ['zloty', 'zlota', 'gold']] as $colors) {
            $pattern = '/\b(?:'.implode('|', $colors).')\b/';
            if (preg_match($pattern, $query) && ! preg_match($pattern, $title)) { return false; }
        }
        $gender = static function (string $text): ?string {
            if (preg_match('/\b(women|woman|femme|donna|damsk[a-z]*)\b/', $text)) { return 'women'; }
            if (preg_match('/\b(men|man|homme|uomo|herren|mesk[a-z]*)\b/', $text)) { return 'men'; }
            if (preg_match('/\bunisex\b/', $text)) { return 'unisex'; }
            return null;
        };
        if ($gender($query) !== null && $gender($query) !== $gender($title)) {
            return false;
        }
        foreach (['lite', 'pro', 'max', 'ultra', 'plus', 'mini', 'elixir'] as $modifier) {
            if ((preg_match('/\b'.$modifier.'\b/', $query) === 1) !== (preg_match('/\b'.$modifier.'\b/', $title) === 1)) {
                return false;
            }
        }
        preg_match_all('/\b\d+(?:[.,]\d+)?\s*(?:ml|kg|gb|tb|cm|mm|g|l)?\b/', $query, $numbers);
        $compactTitle = preg_replace('/\s+/', '', $title);
        foreach ($numbers[0] as $number) {
            $number = preg_replace('/\s+/', '', $number);
            if (! preg_match('/(?<!\d)'.preg_quote(str_replace(',', '.', $number), '/').'(?!\d)/', str_replace(',', '.', $compactTitle))) {
                return false;
            }
        }
        preg_match_all('/[a-z0-9]{3,}/', $query, $matches);
        $tokens = array_unique($matches[0]);
        if ($tokens === []) {
            return true;
        }
        $matched = count(array_filter($tokens, fn ($token) => str_contains($title, $token)));
        return $matched / count($tokens) >= (float) SearchPreferences::defaults()['minimum_title_overlap'];
    }

    private function rejected(string $reason): array
    {
        return ['verified_offer' => false, 'availability' => null, 'price_currency' => null,
            'verification_version' => self::VERSION, 'verified_at' => now(), 'verification_reason' => $reason,
            'price' => null, 'strategies' => [], 'image' => null];
    }

    private function hasType(array $node, array $types): bool
    {
        $actual = array_map(fn ($type) => strtolower(Str::afterLast((string) $type, '/')), (array) ($node['@type'] ?? []));
        return (bool) array_intersect($actual, array_map('strtolower', $types));
    }

    private function collectNodes(mixed $value, array &$nodes): void
    {
        if (! is_array($value)) { return; }
        if (array_is_list($value)) {
            foreach ($value as $item) { $this->collectNodes($item, $nodes); }
        } else {
            $nodes[] = $value;
            $this->collectNodes($value['@graph'] ?? null, $nodes);
        }
    }

    private function primaryProduct(array $products, string $url, Crawler $dom): ?array
    {
        if (count($products) === 1) { return $products[0]; }
        // The tracking scraper must read the same product as verification. A page
        // with several root Product objects is ambiguous for its generic schema rule.
        return null;
    }

    private function offer(mixed $offers, array $nodes): ?array
    {
        if (! is_array($offers)) { return null; }
        if (isset($offers['@id']) && ! isset($offers['price'])) {
            $offers = collect($nodes)->firstWhere('@id', $offers['@id']) ?? $offers;
        }
        if (array_is_list($offers)) {
            // Multiple variants/sellers need a concrete product URL, not a min price.
            return count($offers) === 1 ? $this->offer($offers[0], $nodes) : null;
        }
        return $this->hasType($offers, ['AggregateOffer']) ? null : $offers;
    }

    private function image(mixed $value): ?string
    {
        if (is_string($value)) { return $value; }
        if (is_array($value)) { return $this->image($value['url'] ?? $value[0] ?? null); }
        return null;
    }
}
