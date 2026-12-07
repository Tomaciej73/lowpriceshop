<?php

namespace App\Services;

use App\Enums\ScraperStrategyType;
use App\Enums\StockStatus;
use App\Rules\PublicHttpUrl;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ExaOfferReader
{
    private const array RETRYABLE = ['access_denied', 'fetch_timeout', 'fetch_failed', 'unconfirmed_product', 'unconfirmed_price'];

    public function canRead(string $url, ?string $reason): bool
    {
        return (int) config('search_offers.max_exa_reads') > 0
            && in_array($reason, self::RETRYABLE, true)
            && ! OfferUrl::isListing($url)
            && app(SearchFallbackService::class)->isConfigured('exa');
    }

    /** Fetch evidence for this exact offer, with no paid fallback when Exa's budget is exhausted. */
    public function read(string $url, array $original): array
    {
        if (! $this->canRead($url, $original['verification_reason'] ?? null)
            || Validator::make(['url' => $url], ['url' => [app(PublicHttpUrl::class)]])->fails()) {
            return $original;
        }

        $response = app(SearchFallbackService::class)->request('exa', fn (): array => app(ExaSearchService::class)->readOffer($url));
        $page = $response['page'] ?? [];
        $evidence = $this->offerEvidence($url, $page);
        logger()->log($response['status'] === 'ok' ? 'info' : 'warning', 'Zakończono zapasowy odczyt strony oferty przez Exa.', [
            'event' => 'search.exa_contents', 'host' => parse_url($url, PHP_URL_HOST), 'status' => $response['status'],
            'outcome' => $evidence['verification_reason'] ?? 'no_evidence',
        ]);

        return array_replace($original, $evidence);
    }

    private function offerEvidence(string $url, array $page): array
    {
        $title = $page['title'] ?? null;
        $text = $page['text'] ?? null;
        if (! is_string($title) || blank($title) || ! is_string($text) || blank($text)) {
            return [];
        }

        // Restrict extraction to fields near the main page heading. Keep only the
        // actual merchant text, excluding older prices, shipping and instalments.
        $text = Str::limit(str_replace(['**', '__'], '', $text), 5000, end: '');
        if (preg_match('/^#\\h+([^\\r\\n]+)\\R/mu', $text, $heading)) {
            $text = Str::after($text, $heading[0]);
        }
        $text = preg_split('/^#{1,6}\h+(?:polecane|podobne produkty|opinie|recommended|related products|reviews)\b/imu', $text, 2)[0];
        $quote = $this->currentPrice($text);
        $identity = $this->identity($text);
        $status = $this->availability($text);
        if ($quote === null && $status === null && $identity === []) {
            return [];
        }

        $singleOffer = OfferUrl::hasOfferPath($url)
            && ! preg_match('/\b(?:wybierz rozmiar|wybierz kolor|choose (?:a )?(?:size|colou?r)|select (?:a )?(?:size|colou?r)|compare offers|porównaj oferty)\b/iu', $text);
        $status = $singleOffer ? $status : null;
        $verified = $quote !== null && $status === StockStatus::InStock;
        $identifiers = isset($identity['upc']) ? [$identity['upc']] : [];

        return [
            'title' => Str::limit(trim(strip_tags($heading[1] ?? $title)), 255, end: ''),
            'canonical_url' => $url,
            'price' => $quote['price'] ?? null,
            'price_currency' => $quote['currency'] ?? null,
            'product_identity' => $identity + ['read_source' => 'Exa'],
            'product_identifiers' => $identifiers,
            'availability' => $status?->value,
            'verified_offer' => $verified,
            'verified_at' => now(),
            'verification_version' => SearchOfferVerifier::VERSION,
            'verification_reason' => $verified ? 'confirmed' : ($status?->isUnavailable() ? 'unavailable' : 'unknown_availability'),
            'strategies' => $verified ? collect(['title', 'price', 'image', 'availability'])
                ->mapWithKeys(fn (string $field): array => [$field => ['type' => ScraperStrategyType::SchemaOrg->value, 'value' => null]])->all() : [],
        ];
    }

    private function currentPrice(string $text): ?array
    {
        preg_match_all('/^\h*(?:[-*]\h+)?(?:aktualna cena|cena(?: sprzedaży)?|current price|sale price|price|aktueller preis|preis|prix(?: actuel)?|precio(?: actual)?|prezzo|preço)\h*:?\h*(?:\R\h*)?([^\r\n]+)/imu', $text, $matches);
        $quotes = [];
        foreach ($matches[1] as $amount) {
            $amount = preg_split('/\h+(?=poprzednia cena|najniższa cena|previous price|regular price|was\b)/iu', trim($amount), 2)[0];
            $amount = preg_replace('/(?<=\d)[.,](?=\d{3}(?:[.,]\d{2}\b|[.,]\d{3}\b|\h|\b))/u', ' ', $amount);
            $amount = str_replace(['US$', 'CA$', 'AU$', 'NZ$'], ['USD ', 'CAD ', 'AUD ', 'NZD '], $amount);
            if ($quote = SearchLeadPrice::fromSnippet($amount, 'Exa')) {
                $quotes[$quote['currency'].':'.$quote['price']] = $quote;
            }
        }

        return count($quotes) === 1 ? reset($quotes) : null;
    }

    private function availability(string $text): ?StockStatus
    {
        if (preg_match('/^\h*(?:[-*]\h+)?(?:(?:dostępność|availability|verfügbarkeit|disponibilité|disponibilidad|disponibilità)\h*:\h*)?(?:niedostępny|niedostępna|produkt niedostępny|brak w magazynie|out of stock|sold out|nicht verfügbar|rupture de stock|agotado|esaurito)\h*\.?\h*$/imu', $text)) {
            return StockStatus::OutOfStock;
        }

        return preg_match('/^\h*(?:[-*]\h+)?(?:(?:dostępność|availability|verfügbarkeit|disponibilité|disponibilidad|disponibilità)\h*:\h*)?(?:dostępny|dostępna|w magazynie|in stock|available|auf lager|en stock|disponible|disponibile)\h*\.?\h*$/imu', $text)
            ? StockStatus::InStock : null;
    }

    private function identity(string $text): array
    {
        $attributes = [
            'color' => 'kolor|colou?r', 'size' => 'rozmiar|size', 'capacity' => 'pojemność|storage capacity|capacity',
            'variant_id' => 'sku|variant id|id wariantu', 'model' => 'model', 'part_number' => 'mpn|numer katalogowy|part number', 'upc' => 'ean|gtin|upc',
        ];
        $identity = [];
        foreach ($attributes as $field => $labels) {
            preg_match_all('/^\h*(?:[-*]\h+)?(?:'.$labels.')\h*:\h*([^\r\n]{1,100})$/imu', $text, $matches);
            $values = array_unique(array_map(trim(...), $matches[1]));
            if (count($values) === 1 && ($field !== 'upc' || SearchOfferVerifier::isGtin(reset($values)))) {
                $identity[$field] = strip_tags(reset($values));
            }
        }

        return $identity;
    }
}
