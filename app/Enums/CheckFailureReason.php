<?php

namespace App\Enums;

/**
 * Why a listing's last check failed, when the reason is known.
 */
enum CheckFailureReason: string
{
    case PriceBelowRange = 'price_below_range';
    case PriceAboveRange = 'price_above_range';
    case FetchTimeout = 'fetch_timeout';
    case InsecureRedirect = 'insecure_redirect';
    case AccessDenied = 'access_denied';

    public function label(?string $locale = null): string
    {
        return __(match ($this) {
            self::PriceBelowRange => 'price under the product\'s "Ignore if under" amount',
            self::PriceAboveRange => 'price over the product\'s "Ignore if over" amount',
            self::FetchTimeout => 'Store request timed out',
            self::InsecureRedirect => 'HTTPS to HTTP redirect blocked',
            self::AccessDenied => 'Store denied access',
        }, locale: $locale);
    }
}
