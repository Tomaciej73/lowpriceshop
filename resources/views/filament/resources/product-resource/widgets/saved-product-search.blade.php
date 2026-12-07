@php
    use App\Enums\StockStatus;
    use App\Services\CurrencyConverter;
    use App\Services\OfferUrl;
@endphp

<x-filament::section :heading="__('Saved results for :query', ['query' => $savedSearch->query])" :description="__('Prices and availability recorded on :date.', ['date' => $savedSearch->created_at->format('Y-m-d H:i')])">
    @forelse (array_filter([__('Confirmed offers') => $savedSearch->offers, __('Additional product leads') => $savedSearch->leads]) as $heading => $rows)
        <h3 class="text-sm font-semibold">{{ $heading }}</h3>
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($rows as $row)
                @php
                    $url = OfferUrl::normalize((string) ($row['url'] ?? ''));
                    $currency = $row['price_currency'] ?? $row['currency'] ?? null;
                    $stock = StockStatus::tryFrom((string) ($row['availability'] ?? ''));
                @endphp
                @if ($url !== null)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <div class="min-w-0 flex-1">
                            <a class="font-medium text-primary-600 hover:underline dark:text-primary-400" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ filled($row['title'] ?? null) ? $row['title'] : parse_url($url, PHP_URL_HOST) }}</a>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ parse_url($url, PHP_URL_HOST) }}</p>
                            @if ($variant = \App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable::variantDetails($row['product_identity'] ?? []))
                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ $variant }}</p>
                            @endif
                            @if ($readSource = data_get($row, 'product_identity.read_source'))
                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Read via :provider', ['provider' => $readSource]) }}</p>
                            @endif
                        </div>
                        @if ($currency && filled($row['price'] ?? null))
                            <span class="font-medium">{{ CurrencyConverter::new()->offerPrice((float) $row['price'], $currency, date: $row['verified_at'] ?? $row['checked_at'] ?? $savedSearch->created_at, viewer: auth()->user())->text() }}</span>
                        @endif
                        @if ($stock)
                            <x-filament::badge :color="$stock->getColor()">{{ $stock->getLabel() }}</x-filament::badge>
                        @endif
                    </li>
                @endif
            @endforeach
        </ul>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No offers were found in this search.') }}</p>
    @endforelse
</x-filament::section>
