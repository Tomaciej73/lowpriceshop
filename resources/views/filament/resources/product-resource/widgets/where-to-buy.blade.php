<x-filament-widgets::widget>
    <section class="pb-panel pb-where" aria-labelledby="pb-where-heading">
        <header class="pb-panel__head">
            <div>
                <h2 id="pb-where-heading" class="pb-panel__title">{{ __('Where to buy') }}</h2>
                <p class="pb-panel__sub">
                    @if ($page->mixedCurrencies)
                        {{ __('These listings use different currencies, so they are not ranked.') }}
                    @else
                        {{ $unit ? __('Sorted by price per :unit. Pack price is what you pay.', ['unit' => $unit]) : __('Sorted by price, in-stock listings first.') }}
                    @endif
                </p>
            </div>
        </header>

        @if ($rows->isEmpty())
            <p class="pb-panel__empty">{{ __('No listings yet. Add a URL to start tracking prices.') }}</p>
        @else
            <div class="pb-where__scroll">
                <table class="pb-where__table">
                    <thead>
                        <tr>
                            <th>{{ __('Store') }}</th>
                            <th class="pb-num">{{ $unit ? __('Per :unit', ['unit' => $unit]) : __('Price') }}</th>
                            @if ($unit)
                                <th class="pb-num">{{ __('Pack price') }}</th>
                            @endif
                            <th class="pb-num">{{ __('30 days') }}</th>
                            <th class="pb-where__spark-col">{{ __('90 days') }}</th>
                            <th>{{ __('Checked') }}</th>
                            <th><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $unavailable = $row['stock']?->isUnavailable() === true;
                                $buyable = $row['cache'] !== null && ! $unavailable;
                                $firstAvailable = $loop->first && $buyable;
                                $best = $firstAvailable && $isGoodToBuy;
                                $listingAlertEnabled = $row['urlId'] !== null && $listingAlerts->has($row['urlId']);
                                $alertEnabled = $productAlertEnabled || $listingAlertEnabled;
                            @endphp
                            <tr @class(['is-best' => $best])>
                                <td class="pb-where__c-store">
                                    <div class="pb-where__store">
                                        {{ $row['store'] }}
                                        @if ($unavailable)
                                            @php
                                                $hintId = 'pb-stock-'.$this->getId().'-'.$loop->index;
                                                $hint = $alertEnabled
                                                    ? __('We will notify you when this offer is back in stock.')
                                                    : __('Enable the availability alert to be notified when this offer is back in stock.');
                                            @endphp
                                            <span
                                                class="pb-pill pb-pill--fair cursor-help"
                                                tabindex="0"
                                                aria-describedby="{{ $hintId }}"
                                                x-data="{}"
                                                x-tooltip="{ content: @js($hint), theme: $store.theme, placement: 'top-start', maxWidth: 260, interactive: true, appendTo: () => document.body, aria: { content: null, expanded: false } }"
                                                x-on:keydown.escape.window="$el._tippy?.hide()"
                                                x-on:click="$el._tippy?.show()"
                                            >{{ $row['stock']->getLabel() }}</span>
                                            <span id="{{ $hintId }}" class="sr-only">{{ $hint }}</span>
                                        @elseif (! $buyable)
                                            <span class="pb-pill pb-pill--fair">{{ $row['hasVisiblePrice'] ? __('Availability unconfirmed') : __('Waiting for the first price') }}</span>
                                        @elseif ($firstAvailable && $ranked)
                                            <span @class(['pb-pill', 'pb-pill--good' => $isGoodToBuy, 'pb-pill--fair' => ! $isGoodToBuy]) @if ($unit) title="{{ __('Lowest price per :unit', ['unit' => $unit]) }}" @endif>{{ $isGoodToBuy ? __('Best value') : __('Cheapest here') }}</span>
                                        @endif
                                    </div>
                                    @if ($row['pack'])
                                        <div class="pb-where__pack">{{ $row['pack'] }}</div>
                                    @endif
                                </td>
                                <td class="pb-num pb-where__price pb-where__c-unit" @if ($row['priceTitle']) title="{{ $row['priceTitle'] }}" @endif>
                                    {{ $row['hasVisiblePrice'] ? $row['unitPrice'] : '-' }}
                                    @if ($row['hasVisiblePrice'] && $row['unitPriceEquivalent'] !== null)
                                        <span class="pb-where__currency block whitespace-nowrap">({{ $row['unitPriceEquivalent'] }})</span>
                                    @elseif ($row['showCurrency'])
                                        <span class="pb-where__currency">{{ $row['currency'] }}</span>
                                    @endif
                                </td>
                                @if ($unit)
                                    <td class="pb-num pb-where__c-pack" data-label="{{ __('Pack') }}" @if ($row['packPriceTitle']) title="{{ $row['packPriceTitle'] }}" @endif>
                                        {{ $row['packPrice'] ?? '-' }}
                                        @if ($row['hasVisiblePrice'] && $row['packPriceEquivalent'] !== null)
                                            <span class="pb-where__currency block whitespace-nowrap">({{ $row['packPriceEquivalent'] }})</span>
                                        @endif
                                    </td>
                                @endif
                                <td class="pb-num pb-where__c-delta" data-label="{{ __('30 days') }}">
                                    <span class="pb-list-delta pb-tone-{{ $row['delta30Tone'] }}">{{ $row['delta30'] ?? '-' }}</span>
                                </td>
                                <td class="pb-where__spark-col">
                                    @if ($row['sparkline'])
                                        <svg viewBox="0 0 100 28" width="96" height="28" aria-hidden="true" class="pb-spark pb-spark--{{ $row['delta30Tone'] }}">
                                            <path d="{{ $row['sparkline'] }}" />
                                        </svg>
                                        <span class="sr-only">{{ $row['delta30'] ? __('Price change in the last 30 days: :delta', ['delta' => $row['delta30']]) : __('No price change in the last 30 days') }}</span>
                                    @endif
                                </td>
                                <td class="pb-where__checked pb-where__c-checked">
                                    @if ($row['stale'])
                                        <span class="pb-pill pb-pill--health">
                                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3.5 w-3.5" />{{ $row['checkedAgo'] ?? __('Never') }}
                                        </span>
                                        @if ($row['checkReason'])
                                            <div class="mt-1 max-w-40 whitespace-normal">{{ $row['checkReason'] }}</div>
                                        @endif
                                    @else
                                        {{ $row['checkedAgo'] ?? '-' }}
                                    @endif
                                </td>
                                <td class="pb-where__c-actions">
                                    <div class="pb-where__actions">
                                        @if ($row['url'])
                                            <a
                                                href="{{ $row['url'] }}"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                @class(['pb-btn-neutral', 'pb-btn-buy' => $best])
                                                @if ($buyable) aria-label="{{ __('Buy at :store', ['store' => $row['store']]) }}" @else title="{{ $row['url'] }}" @endif
                                            >{{ $buyable ? __('Buy') : __('View') }}<x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="h-4 w-4" /></a>
                                        @endif
                                        @if ($row['urlId'])
                                            @if ($unavailable && ! $alertEnabled)
                                                <button type="button" class="pb-btn-neutral" wire:click="mountAction('stockAlert', { url: {{ (int) $row['urlId'] }}, enabled: true })">
                                                    <x-filament::icon icon="heroicon-m-bell" class="h-4 w-4" />{{ __('Notify when available') }}
                                                </button>
                                            @endif
                                            @include('filament.resources.product-resource.widgets.where-to-buy-menu', [
                                                'urlId' => $row['urlId'],
                                                'store' => $row['store'],
                                                'offerAlertEnabled' => $listingAlertEnabled,
                                                'allOffersAlertEnabled' => $productAlertEnabled,
                                                'unavailable' => $unavailable,
                                            ])
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <x-filament-actions::modals />
</x-filament-widgets::widget>
