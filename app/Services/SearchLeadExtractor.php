<?php

namespace App\Services;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

/** One hop from a product mention to candidate offers, never a recursive crawler. */
class SearchLeadExtractor
{
    public function queryFromUrl(string $url): ?string
    {
        if (! app(SearchOfferVerifier::class)->permitsUrl($url)) { return null; }
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        foreach (array_reverse(explode('/', $path)) as $segment) {
            $slug = preg_replace('/\.[a-zA-Z]{2,5}$/', '', rawurldecode($segment));
            $slug = preg_replace('/-CID\d+-ID[a-z0-9]+$/i', '', $slug);
            $slug = preg_replace('/(?:^|[-_])\d{7,}(?:[-_]|$)/', ' ', $slug);
            $name = trim(preg_replace('/[-_\s]+/u', ' ', $slug) ?? '');

            if (mb_strlen($name) >= 12 && preg_match('/\p{L}{3,}/u', $name)) {
                return $name;
            }
        }

        return null;
    }

    public function links(string $html, string $source, string $query, SearchPreferences $preferences): array
    {
        if (trim($html) === '') { return []; }
        $links = [];
        $maximum = max(0, (int) config('search_offers.max_linked_candidates', 8));
        $dom = new Crawler($html);
        $product = StructuredProductData::primary(StructuredProductData::fromHtml($html, $source), $source);
        $relevantComparison = $product && StructuredProductData::hasType((array) ($product['offers'] ?? []), ['AggregateOffer'])
            && app(SearchOfferVerifier::class)->matchesQuery($query, (string) ($product['name'] ?? ''));
        foreach ($dom->filter('a[href]') as $anchor) {
            if (count($links) >= $maximum) { break; }
            if (! $anchor instanceof \DOMElement || $anchor->hasAttribute('download') || $anchor->getAttribute('itemprop') === 'image'
                || str_starts_with($anchor->getAttribute('type'), 'image/')) { continue; }
            try {
                $uri = UriResolver::resolve(new Uri($source), new Uri(trim($anchor->getAttribute('href'))))->withFragment('');
                $url = OfferUrl::normalize((string) $uri);
                $host = strtolower($uri->getHost());
                foreach ($anchor->getElementsByTagName('img') as $image) {
                    if ($url === OfferUrl::normalize($image->getAttribute('src'), $source)) { continue 2; }
                }
                if (! $url || ! app(SearchOfferVerifier::class)->permitsUrl($url) || $url === $source
                    || ! in_array($uri->getPort(), [null, 80, 443], true)
                    || ! str_contains($host, '.') || str_ends_with($host, '.local')
                    || (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
                        && ! filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
                    continue;
                }
                $text = trim(preg_replace('/\s+/u', ' ', $anchor->textContent));
                $context = Str::limit($text.' '.rawurldecode($uri->getPath()), 1000, '');
                $parent = $anchor->parentNode;
                for ($depth = 0; $parent && $depth < 3; $depth++, $parent = $parent->parentNode) {
                    if (in_array(strtolower($parent->nodeName), ['p', 'li', 'blockquote', 'td'], true)
                        && mb_strlen($parent->textContent) <= 1200) {
                        $context .= ' '.$parent->textContent;
                        break;
                    }
                }
                $merchantLink = $relevantComparison && (str_contains($anchor->getAttribute('class'), 'go-to-shop')
                    || preg_match('~/(?:click|redirect)/offer/?~i', $uri->getPath()));
                if ((! $merchantLink && ! app(SearchOfferVerifier::class)->matchesQuery($query, $context))
                    || ! $preferences->allowsResult($context, $url)) { continue; }
                $links[$url] = ['url' => $url, 'title' => app(SearchOfferVerifier::class)->matchesQuery($query, $text) ? $text : $query,
                    'snippet' => null, 'thumbnail' => null, 'domain' => $host, 'store_id' => null,
                    'source_url' => $source, 'from_mention' => true];
            } catch (Throwable) {
                // Invalid links are normal in pages returned by external sources.
            }
        }
        return array_values($links);
    }
}
