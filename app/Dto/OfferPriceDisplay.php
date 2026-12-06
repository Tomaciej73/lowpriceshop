<?php

namespace App\Dto;

final readonly class OfferPriceDisplay
{
    public function __construct(
        public string $primary,
        public ?string $secondary = null,
        public ?string $hint = null,
        public ?string $currency = null,
    ) {}

    public function text(): string
    {
        return $this->secondary === null ? $this->primary : $this->primary.' ('.$this->secondary.')';
    }
}
