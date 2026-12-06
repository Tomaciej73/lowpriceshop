<?php

namespace App\Services;

use App\Models\Url;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class OfferUrl
{
    public static function normalize(string $url, ?string $base = null): ?string
    {
        try {
            $uri = $base ? UriResolver::resolve(new Uri($base), new Uri($url)) : new Uri($url);
            if (! in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') { return null; }
            $query = array_filter(explode('&', $uri->getQuery()), fn ($pair) => ! preg_match('/^(utm_|gclid$|fbclid$|gad_source$|msclkid$)/i', urldecode(explode('=', $pair, 2)[0])));
            return (string) $uri->withHost(strtolower($uri->getHost()))->withFragment('')->withQuery(implode('&', $query));
        } catch (Throwable) { return null; }
    }

    public static function isPage(string $url): bool
    {
        $url = self::normalize($url);
        if ($url === null) { return false; }
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        return ! preg_match('/\.(?:avif|bmp|gif|ico|jpe?g|png|svg|webp|pdf|zip|rar|mp[34]|webm|woff2?|ttf|css|js|map)(?:$|\/)/i', $path);
    }

    public static function isListing(string $url): bool
    {
        $path = strtolower(trim((string) parse_url($url, PHP_URL_PATH), '/'));
        $host = Url::normalizeHost((string) parse_url($url, PHP_URL_HOST));

        return in_array($path, ['listing', 'search', 'szukaj'], true)
            || (preg_match('/(^|\.)allegro\.[a-z.]+$/', $host) && str_starts_with($path, 'produkt/'))
            || ($host === 'allegrolokalnie.pl' && preg_match('~^oferty(?:/|$)~', $path))
            || ($host === 'olx.pl' && preg_match('~^(?:d/)?oferty(?:/|$)|(?:^|/)q-[^/]+(?:/|$)~', $path))
            || (str_starts_with($host, 'vinted.') && preg_match('~^catalog(?:/|$)~', $path));
    }

    public static function hasOfferPath(string $url): bool
    {
        return ! self::isListing($url)
            && preg_match('~^/(?:d/)?(?:oferta|items?|p|product|products)/[^/]+~i', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    public static function canonical(Crawler $dom, string $page): string
    {
        $original = self::normalize($page) ?? $page;
        foreach ($dom->filter('link[rel~="canonical"]') as $link) {
            if (! $link instanceof \DOMElement) {
                continue;
            }
            $candidate = self::normalize($link->getAttribute('href'), $page);
            if (! $candidate || ! self::isPage($candidate) || self::isListing($candidate)
                || strtolower((string) parse_url($candidate, PHP_URL_HOST)) !== strtolower((string) parse_url($original, PHP_URL_HOST))
                || (parse_url($original, PHP_URL_SCHEME) === 'https' && parse_url($candidate, PHP_URL_SCHEME) !== 'https')
                || (parse_url($candidate, PHP_URL_PATH) === '/' && parse_url($original, PHP_URL_PATH) !== '/')) { continue; }
            // A group-level canonical must not remove the selected size / colour / SKU.
            parse_str((string) parse_url($original, PHP_URL_QUERY), $selected);
            parse_str((string) parse_url($candidate, PHP_URL_QUERY), $declared);
            foreach ($selected as $key => $value) {
                if (! array_key_exists($key, $declared) || $value !== $declared[$key]) { return $original; }
            }
            return $candidate;
        }
        return $original;
    }
}
