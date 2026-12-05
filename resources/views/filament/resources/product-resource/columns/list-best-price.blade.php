@php
    $latestPrice = \App\Dto\ProductCardDto::for($getRecord())->latestPrice;
@endphp
<div class="pb-list-num">
    @if ($latestPrice?->hasVisiblePrice())
        @php($price = $latestPrice->displayPrice(auth()->user()))
        <div class="pb-list-price">
            {{ $price->primary }}@if ($latestPrice->hasPriceFactor())<span class="pb-list-unit"> / {{ $latestPrice->getUnitOfMeasure() }}</span>@endif
        </div>
        <x-secondary-offer-price :price="$price" class="pb-list-muted" />
        <div class="pb-list-muted">{{ $latestPrice->getStoreName() }}</div>
    @else
        <div class="pb-list-muted">{{ __('Unavailable') }}</div>
    @endif
</div>
