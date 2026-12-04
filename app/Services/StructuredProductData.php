<?php

namespace App\Services;

use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;

/** Merge JSON-LD fragments by identity before deciding whether products differ. */
class StructuredProductData
{
    public static function hasType(array $node, array $types): bool
    {
        $actual = array_map(fn ($type) => strtolower(Str::afterLast((string) $type, '/')), (array) ($node['@type'] ?? []));
        return (bool) array_intersect($actual, array_map('strtolower', $types));
    }

    public static function nodes(array $documents, ?string $page = null): array
    {
        $flat = [];
        $walk = function (mixed $value) use (&$walk, &$flat): void {
            if (! is_array($value)) { return; }
            if (array_is_list($value)) { foreach ($value as $item) { $walk($item); } return; }
            $flat[] = $value;
            foreach (['@graph', 'mainEntity', 'hasVariant'] as $key) { $walk($value[$key] ?? null); }
        };
        $walk($documents);
        $merged = [];
        foreach ($flat as $index => $node) {
            $id = is_string($node['@id'] ?? null) ? (OfferUrl::normalize($node['@id'], $page) ?? $node['@id']) : 'anonymous:'.$index;
            // Fragments identify distinct variants even when their page URL is shared.
            $fragment = is_string($node['@id'] ?? null) ? parse_url($node['@id'], PHP_URL_FRAGMENT) : null;
            if ($fragment !== null) { $id .= '#'.$fragment; }
            $merged[$id] = isset($merged[$id]) ? self::merge($merged[$id], $node) : $node;
        }
        return array_values(array_unique($merged, SORT_REGULAR));
    }

    private static function merge(array $old, array $new): array
    {
        foreach ($new as $key => $value) {
            if ($value === null || $value === '') { continue; }
            if (in_array($key, ['price', 'priceCurrency', 'availability'], true) && isset($old[$key])
                && $old[$key] !== $value && ! (is_numeric($old[$key]) && is_numeric($value) && (float) $old[$key] === (float) $value)) {
                $old[$key === 'availability' ? '_ambiguous_availability' : '_ambiguous_price'] = true;
            }
            if ($key === '@type') { $old[$key] = array_values(array_unique([...((array) ($old[$key] ?? [])), ...((array) $value)])); }
            elseif (is_array($value) && ! array_is_list($value) && is_array($old[$key] ?? null) && ! array_is_list($old[$key])) { $old[$key] = self::merge($old[$key], $value); }
            else { $old[$key] = $value; }
        }
        return $old;
    }

    public static function fromHtml(string $html, ?string $page = null): array
    {
        $documents = [];
        foreach ((new Crawler($html))->filter('script[type="application/ld+json"]') as $script) {
            $decoded = json_decode($script->textContent, true);
            if (is_array($decoded)) { $documents[] = $decoded; }
        }
        return self::nodes($documents, $page);
    }

    public static function primary(array $nodes, ?string $page = null): ?array
    {
        $products = array_values(array_filter($nodes, fn ($node) => self::hasType($node, ['Product'])));
        if (count($products) === 1) { return $products[0]; }
        if (! $page || $products === []) { return null; }
        $page = OfferUrl::normalize($page);
        foreach ($nodes as $node) {
            if (! self::hasType($node, ['WebPage', 'ItemPage'])) { continue; }
            $entity = $node['mainEntity'] ?? null;
            $id = is_string($entity) ? $entity : (is_array($entity) ? ($entity['@id'] ?? null) : null);
            if ($id) {
                $selected = array_values(array_filter($products, fn ($product) => ($product['@id'] ?? null) === $id));
                if (count($selected) === 1) { return $selected[0]; }
            }
        }
        $selected = array_values(array_filter($products, function ($product) use ($page) {
            $url = $product['url'] ?? data_get($product, 'offers.url') ?? $product['@id'] ?? null;
            return is_string($url) && OfferUrl::normalize($url, $page) === $page;
        }));
        return count($selected) === 1 ? $selected[0] : null;
    }
}
