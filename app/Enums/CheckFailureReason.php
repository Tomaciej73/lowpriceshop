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

    public function label(): string
    {
        return match ($this) {
            self::PriceBelowRange => __('price under the product\'s "Ignore if under" amount'),
            self::PriceAboveRange => __('price over the product\'s "Ignore if over" amount'),
            self::FetchTimeout => __('Store request timed out'),
            self::InsecureRedirect => __('HTTPS to HTTP redirect blocked'),
            self::AccessDenied => __('Store denied access'),
        };
    }
}
