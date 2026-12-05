<span>
    @php($viewer = auth()->user())
    <strong class="font-bold">{{ $viewer?->primary_currency === null ? $cache->getPriceFormatted() : $cache->displayPrice($viewer, unit: false)->text() }}</strong> {{ __('for') }}
    {{ (float) $cache->getPriceFactor() }} {{ $cache->getUnitOfMeasurePlural() ?? __('units') }}
</span>
