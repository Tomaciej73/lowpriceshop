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
    public const int VERSION = 6;

    public function verifyWithExa(string $url): array
    {
        $offer = $this->verifyUrl($url);

        return app(ExaOfferReader::class)->read($url, $offer);
    }

    /** Include explicit variant attributes in matching, including when a shop omits them from the title. */
    public static function matchTitle(array $offer): string
    {
        $attributes = array_intersect_key((array) ($offer['product_identity'] ?? []), array_flip(['color', 'size', 'capacity']));

        return trim(implode(' ', [$offer['title'] ?? '', ...array_values(array_filter($attributes, is_string(...)))]));
    }

    public function permitsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (! OfferUrl::isPage($url)) { return false; }
        $host = strtolower(trim($parts['host'], '[]'));
        return $host !== 'localhost' && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.local')
            && (! filter_var($host, FILTER_VALIDATE_IP)
                || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
    }

    /** Fetch fresh HTML, retaining the existing SSRF guards and store-specific rules. */
    public function verifyUrl(string $url, bool $canonicalHop = false): array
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
            if (! empty($scraped[ScrapeUrl::BLOCKED_PAGE_KEY])) {
                return $this->rejected('access_denied');
            }
            $html = $scraped['body'] ?? '';
            if (! empty($scraped[ScrapeUrl::NOT_FOUND_KEY])) {
                return $this->rejected('unavailable');
            }
            if (! empty($scraped[ScrapeUrl::SCRAPE_FAILED_KEY]) || (! empty($scraped['errors']) && $html === '')) {
                return $this->rejected(ScrapeUrl::failureReason($scraped['errors'] ?? []));
            }
        } else {
            $page = WebScraper::http()->from($url)->setUseCache(false)
                ->setConnectTimeout($timeout)->setRequestTimeout($timeout)->get();
            if ($page instanceof Utf8WebScraperHttp) { $url = $page->getResponseUrl() ?? $url; }
            if ($page instanceof Utf8WebScraperHttp && preg_match('~^(?:image/|audio/|video/|application/pdf)~i', (string) $page->getResponseContentType())) {
                return $this->rejected('excluded_url') + ['is_asset' => true];
            }
            $status = $page instanceof Utf8WebScraperHttp ? $page->getResponseStatus() : null;
            if (in_array($status, [404, 410], true)) {
                return $this->rejected('unavailable');
            }
            if ($page->getErrors() || $status >= 400) {
                return $this->rejected(ScrapeUrl::failureReason($page->getErrors()));
            }
            $html = $page->getBody();
            if (ScrapeUrl::looksLikeBlockedPage(['body' => $html])) {
                return $this->rejected('access_denied');
            }
        }
        $result = $this->inspect($url, $html, $store, $scraped);
        $canonical = $result['canonical_url'] ?? $url;
        if (! $canonicalHop && $canonical !== OfferUrl::normalize($url) && ! empty($result['verified_offer'])) {
            $resolved = $this->verifyUrl($canonical, true);
            $identifiersAgree = empty($result['product_identifiers']) || empty($resolved['product_identifiers'])
                || array_intersect($result['product_identifiers'], $resolved['product_identifiers']) !== [];
            if (! empty($resolved['verified_offer']) && $identifiersAgree && $this->matchesQuery((string) $result['title'], (string) $resolved['title'], $resolved['product_identifiers'] ?? [])) { return $resolved; }
            $result['canonical_url'] = OfferUrl::normalize($url) ?? $url;
        }
        return $result;
    }

    /** Pure inspection, also used with offline regression fixtures. */
    public function inspect(string $url, string $html, ?Store $store = null, array $scraped = []): array
    {
        $base = $this->rejected('unconfirmed_product') + ['html' => $html, 'canonical_url' => OfferUrl::normalize($url) ?? $url];
        if (! $this->permitsUrl($url) || trim($html) === '') {
            return array_replace($base, ['verification_reason' => 'excluded_or_empty']);
        }
        $dom = new Crawler($html);
        $nodes = StructuredProductData::fromHtml($html, $url);
        $base['canonical_url'] = OfferUrl::canonical($dom, $url);
        $product = StructuredProductData::primary($nodes, $base['canonical_url']) ?? StructuredProductData::primary($nodes, $url);
        $referencePage = array_filter($nodes, fn ($node) => $this->hasType($node, ['Article', 'BlogPosting', 'NewsArticle', 'DiscussionForumPosting', 'QAPage', 'CollectionPage', 'SearchResultsPage'])
            && (empty($node['url']) || OfferUrl::normalize((string) $node['url'], $url) === OfferUrl::normalize($url)));
        if (OfferUrl::isListing($url) || $referencePage || (! $product && array_filter($nodes, fn ($node) => $this->hasType($node, ['ItemList'])))) {
            return array_replace($base, ['verification_reason' => 'non_offer_page']);
        }
        $products = array_values(array_filter($nodes, fn ($node) => $this->hasType($node, ['Product'])));
        if (count($products) > 1 && ! $product && ! $store) {
            return array_replace($base, ['verification_reason' => 'ambiguous_product']);
        }
        $offer = $this->offer($product['offers'] ?? [], $nodes, $base['canonical_url']);
        if ($product && ! empty($product['offers']) && ! $offer) {
            return array_replace($base, ['verification_reason' => 'aggregate_or_multiple_offers']);
        }

        // A missing stock value must stay unknown. StockStatus's legacy default
        // InStock is useful for tracking, but is not proof for discovery results.
        $availability = empty($offer['_ambiguous_availability']) ? ($offer['availability'] ?? null) : null;
        $price = $offer['price'] ?? data_get($offer, 'priceSpecification.price');
        $currency = $offer['priceCurrency'] ?? data_get($offer, 'priceSpecification.priceCurrency');
        $title = $product['name'] ?? null;
        $strategies = [];
        $availabilityFromSchema = true;
        $microdata = $dom->filter('[itemscope][itemtype$="/Product"]');
        $fields = $microdata->count() === 1 ? SchemaOrgService::microdataValues($microdata, [
            'name', 'price', 'priceCurrency', 'availability', 'brand', 'model', 'mpn', 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14',
        ]) : [];
        if ($product && $offer) {
            $strategies = collect(['title', 'price', 'image', 'availability'])->mapWithKeys(fn ($key) => [$key => ['type' => ScraperStrategyType::SchemaOrg->value, 'value' => null]])->all();
        } elseif ($store && ! empty($scraped['title']) && ! empty($scraped['price'])) {
            $title = $scraped['title'];
            $price = $scraped['price'];
            $currency = $store->currency;
            $availability = $scraped['availability'] ?? null;
            $availabilityFromSchema = false;
            $strategies = $store->scrape_strategy->toArray();
        } elseif ($microdata->count() === 1) {
            $title = $fields['name'] ?? null;
            $price = $fields['price'] ?? null;
            $currency = $fields['priceCurrency'] ?? null;
            $availability = $fields['availability'] ?? null;
            $strategies = collect(['title', 'price', 'image', 'availability'])->mapWithKeys(fn ($key) => [$key => ['type' => 'schema_org', 'value' => null]])->all();
        } elseif (! $product && ! $store) {
            return array_replace($base, [
                'verification_reason' => OfferUrl::hasOfferPath($url) ? 'unconfirmed_product' : 'non_offer_page',
            ]);
        }
        $product ??= $fields;
        $currency = is_string($currency) ? strtoupper(trim($currency)) : '';
        $price = is_scalar($price) ? CurrencyHelper::toFloat($price, locale: $store?->locale, iso: $currency ?: null) : null;
        $base = array_replace($base, [
            'title' => is_string($title) ? trim($title) : null,
            'price' => $price, 'price_currency' => $currency ?: null,
            'strategies' => $strategies, 'store_id' => $store?->id,
            'image' => $this->image($product['image'] ?? $scraped['image'] ?? null),
            'product_identity' => array_filter([
                'brand' => $this->identityLabel($product['brand'] ?? null),
                'model' => $this->identityLabel($product['model'] ?? null),
                'part_number' => $this->identityLabel($product['mpn'] ?? $offer['mpn'] ?? null),
                'color' => $this->identityLabel($product['color'] ?? null),
                'size' => $this->identityLabel($product['size'] ?? null),
                'capacity' => $this->identityLabel($product['storageCapacity'] ?? null),
            ]),
            'product_identifiers' => array_values(array_filter(array_map(
                fn ($key) => is_scalar($product[$key] ?? null) ? trim((string) $product[$key]) : null,
                ['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'],
            ))),
        ]);
        foreach (['gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14'] as $key) {
            if (is_scalar($offer[$key] ?? null) && filled($offer[$key])) { $base['product_identifiers'][] = trim((string) $offer[$key]); }
        }
        $base['product_identifiers'] = array_values(array_unique($base['product_identifiers']));
        if (empty($base['title'])) {
            return array_replace($base, ['verification_reason' => 'unconfirmed_price']);
        }

        $status = null;
        if (is_string($availability) && trim($availability) !== '') {
            $status = $availabilityFromSchema
                ? StockStatus::fromSchemaOrgAvailability($availability)
                : ScrapeUrl::resolveStockStatus($scraped, $store->scrape_strategy->availability);
        }
        // Explicit unavailable messages near the main purchase controls override
        // stale InStock metadata. Text from recommendations/footer is not scanned.
        $unavailable = $dom->filter('[itemprop="availability"], #product-availability, .product-availability, [data-stock-status]');
        foreach ($unavailable as $node) {
            if (! $node instanceof \DOMElement) {
                continue;
            }
            $text = Str::lower(trim($node->textContent.' '.$node->getAttribute('content').' '.$node->getAttribute('data-stock-status')));
            if (preg_match('/niedost[eę]pn|brak\s+(?:na\s+stanie|w\s+magazynie)|out[ -]of[ -]stock|sold[ -]out|discontinued/u', $text)) {
                $status = StockStatus::OutOfStock;
            }
        }
        $hasPrice = $price !== null && $price > 0 && Currencies::exists($currency);

        return array_replace($base, [
            'verified_offer' => $hasPrice && $status === StockStatus::InStock,
            'availability' => $status?->value,
            'verification_reason' => match (true) {
                $status?->isUnavailable() === true => 'unavailable',
                ! $hasPrice => 'unconfirmed_price',
                $status === null => 'unknown_availability',
                default => 'confirmed',
            },
        ]);
    }

    private function identityLabel(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['name'] ?? null;
        }

        return (is_string($value) || is_int($value)) && filled($value) ? Str::limit(trim((string) $value), 128, end: '') : null;
    }

    public static function isGtin(string $value): bool
    {
        return preg_match('/^(?:\d{8}|\d{12,14})$/D', trim($value)) === 1;
    }

    public static function isPartNumberQuery(string $value): bool
    {
        return preg_match('/^(?=[A-Z0-9._-]{4,128}$)(?=.*[A-Z])(?=.*[0-9])[A-Z0-9][A-Z0-9._-]*$/iD', trim($value)) === 1;
    }

    public function matchesQuery(string $query, string $title, array $identifiers = [], ?string $partNumber = null): bool
    {
        if (self::isGtin($query)) {
            return in_array(trim($query), $identifiers, true);
        }
        if (filled($partNumber) && strcasecmp(trim($query), trim($partNumber)) === 0) {
            return true;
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
            'price' => null, 'strategies' => [], 'image' => null, 'product_identifiers' => [], 'product_identity' => []];
    }

    private function hasType(array $node, array $types): bool
    {
        $actual = array_map(fn ($type) => strtolower(Str::afterLast((string) $type, '/')), (array) ($node['@type'] ?? []));
        return (bool) array_intersect($actual, array_map('strtolower', $types));
    }

    private function offer(mixed $offers, array $nodes, ?string $page = null): ?array
    {
        if (! is_array($offers)) { return null; }
        if (isset($offers['@id']) && ! isset($offers['price'])) {
            $reference = collect($nodes)->firstWhere('@id', $offers['@id']);
            if ($reference && $this->hasType($reference, ['Offer', 'AggregateOffer'])) { $offers = array_replace($reference, $offers); }
        }
        if (array_is_list($offers)) {
            $offers = array_values(array_unique($offers, SORT_REGULAR));
            // Multiple variants/sellers need a concrete product URL, not a min price.
            if (count($offers) === 1) { return $this->offer($offers[0], $nodes, $page); }
            $selected = array_values(array_filter($offers, fn ($offer) => is_string($offer['url'] ?? null) && OfferUrl::normalize($offer['url'], $page) === $page));
            return count($selected) === 1 ? $this->offer($selected[0], $nodes, $page) : null;
        }
        if (! empty($offers['_ambiguous_price'])) { return null; }
        if ($this->hasType($offers, ['AggregateOffer'])) {
            if ((int) ($offers['offerCount'] ?? 0) !== 1 || ! isset($offers['lowPrice'])
                || (isset($offers['highPrice']) && (float) $offers['highPrice'] !== (float) $offers['lowPrice'])) { return null; }
            $offers['price'] = $offers['lowPrice'];
        }
        if (! isset($offers['price']) && is_array($offers['priceSpecification'] ?? null)) {
            $specifications = array_is_list($offers['priceSpecification']) ? $offers['priceSpecification'] : [$offers['priceSpecification']];
            $current = array_values(array_filter($specifications, fn ($spec) => isset($spec['price']) && empty($spec['priceType']) && empty($spec['billingDuration'])));
            if (count($current) === 1) { $offers['price'] = $current[0]['price']; $offers['priceCurrency'] ??= $current[0]['priceCurrency'] ?? null; }
        }
        return $offers;
    }

    private function image(mixed $value): ?string
    {
        if (is_string($value)) { return $value; }
        if (is_array($value)) { return $this->image($value['url'] ?? $value[0] ?? null); }
        return null;
    }
}
