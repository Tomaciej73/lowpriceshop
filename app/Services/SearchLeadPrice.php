<?php

namespace App\Services;

use Symfony\Component\Intl\Currencies;

class SearchLeadPrice
{
    /**
     * Read a single explicitly labelled amount from a search excerpt.
     *
     * @return ?array{price: float, currency: string, source: string, read_at: string}
     */
    public static function fromSnippet(string $snippet, string $source): ?array
    {
        $decoded = strip_tags(html_entity_decode($snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim(preg_replace('/[\p{Z}\s]+/u', ' ', $decoded) ?? '');
        $amount = '\d+(?: \d{3})*(?:[.,]\d{1,2})?';
        $unit = '[A-Z]{3}|zł|€|£|\$';
        $pattern = "~(?<![\p{L}\d.,])(?:(?<amount>$amount)\h*(?<unit>$unit)|(?<prefix>$unit)\h*(?<value>$amount))(?![\p{L}\d]|[.,]\d)~u";

        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $quotes = [];
        foreach ($matches as $match) {
            $marker = $match['unit'][0] ?? $match['prefix'][0];
            $currency = match ($marker) {
                'zł' => 'PLN',
                '€' => 'EUR',
                '£' => 'GBP',
                default => $marker,
            };
            if (Currencies::exists($currency) || $currency === '$') {
                $quotes[] = [$match[0], $match['amount'][0] ?? $match['value'][0], $currency];
            }
        }
        if (count($quotes) !== 1) {
            return null;
        }

        [[$matched, $offset], $number, $currency] = $quotes[0];
        $before = substr($text, 0, $offset);
        $after = ltrim(substr($text, $offset + strlen($matched)));
        if (($before !== '' || $after !== '') && (! preg_match('~\b(?:cena|price)\h*:?\h*$~iu', $before)
            || preg_match('~^(?:\p{Pd}|/|per\b|za\b|miesięcznie\b)~iu', $after))) {
            return null;
        }

        $price = (float) str_replace([' ', ','], ['', '.'], $number);
        if ($price <= 0 || ! is_finite($price) || ! Currencies::exists($currency)) {
            return null;
        }

        return ['price' => $price, 'currency' => $currency, 'source' => $source, 'read_at' => now()->toIso8601String()];
    }
}
