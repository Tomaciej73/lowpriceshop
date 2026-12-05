@props(['price'])

@if ($price?->secondary !== null)
    <span {{ $attributes->class(['whitespace-nowrap']) }}>({{ $price->secondary }})</span>
@endif
