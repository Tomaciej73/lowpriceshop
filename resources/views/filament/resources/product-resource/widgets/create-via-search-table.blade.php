<x-filament-widgets::widget class="fi-wi-table">
    {{ $this->table }}

    @if (count($allLeads = $this->getSearchLeads()))
        <div data-search-leads>
        @foreach (['offer', 'reference'] as $kind)
            @php($leads = array_filter($allLeads, fn ($lead) => ($lead['kind'] ?? 'offer') === $kind))
            @if (count($leads))
            <x-filament::section class="mt-6">
            <x-slot name="heading">{{ $kind === 'offer' ? __('Additional product leads') : __('Sources and product mentions') }}</x-slot>
            <x-slot name="description">{{ $kind === 'offer' ? __('Save a store offer to keep checking for a price or a change in availability.') : __('These pages provide context or links to stores. They are not direct store offers.') }}</x-slot>
            <ul class="divide-y divide-gray-200 dark:divide-white/10" data-lead-kind="{{ $kind }}">
                @foreach ($leads as $lead)
                    <li class="py-4 space-y-2 min-w-0" wire:key="lead-{{ hash('sha256', $lead['url']) }}">
                        <div class="flex flex-wrap gap-2 items-start justify-between">
                            <a class="font-semibold text-primary-600 dark:text-primary-400 break-words" href="{{ $lead['url'] }}" target="_blank" rel="noopener noreferrer">{{ $lead['title'] }}</a>
                            <x-filament::badge color="gray">{{ $this->leadStatus($lead['reason']) }}</x-filament::badge>
                        </div>
                        <a class="block text-sm text-gray-600 dark:text-gray-400 break-all whitespace-normal" href="{{ $lead['url'] }}" target="_blank" rel="noopener noreferrer">{{ $lead['url'] }}</a>
                        @if ($variant = \App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable::variantDetails($lead['product_identity'] ?? []))
                            <p class="text-sm text-gray-600 dark:text-gray-400">{{ $variant }}</p>
                        @endif
                        @if ($readSource = data_get($lead, 'product_identity.read_source'))
                            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Read via :provider', ['provider' => $readSource]) }}</p>
                        @endif
                        @if ($lead['snippet'])
                            <p class="text-sm text-gray-600 dark:text-gray-300 break-words">{{ $lead['snippet'] }}</p>
                        @endif
                        @if ($lead['source_url'])
                            <a class="text-sm text-primary-600 dark:text-primary-400" href="{{ $lead['source_url'] }}" target="_blank" rel="noopener noreferrer">{{ __('View the page that linked this offer') }}</a>
                        @endif
                        @if ($kind === 'offer')
                            <div class="flex flex-wrap gap-2 items-center">
                                @if (isset($lead['price'], $lead['currency']))
                                    @php($price = \App\Services\CurrencyConverter::new()->offerPrice($lead['price'], $lead['currency'], date: $lead['checked_at'] ?? null, viewer: auth()->user()))
                                    <span class="text-sm" @if ($price->hint) title="{{ $price->hint }}" @endif>{{ __('Price listed by the store') }} {{ $price->text() }}</span>
                                @elseif (isset($lead['discovery_quote']))
                                    @php($quote = $lead['discovery_quote'])
                                    <span class="text-sm">
                                        {{ __('Indicative price from :source', ['source' => $quote['source']]) }}
                                        {{ \App\Services\CurrencyConverter::new()->offerPrice($quote['price'], $quote['currency'], date: $quote['read_at'], viewer: auth()->user())->text() }}
                                        @if (filled($quote['country'] ?? null))
                                            ({{ $quote['country'] }})
                                        @endif
                                        <time datetime="{{ $quote['read_at'] }}">
                                            {{ __('Read :ago', ['ago' => \Illuminate\Support\Carbon::parse($quote['read_at'])->diffForHumans()]) }}
                                        </time>
                                    </span>
                                    @if ($lead['code_unconfirmed'] ?? false)
                                        <x-filament::badge color="warning">{{ __('Product code unconfirmed') }}</x-filament::badge>
                                    @endif
                                @endif
                                <x-filament::button size="sm" color="gray" wire:click="trackLead('{{ hash('sha256', $lead['url']) }}')" wire:loading.attr="disabled" wire:target="trackLead">
                                    {{ $this->isUnavailable($lead) ? __('Watch and notify when available') : __('Watch offer') }}
                                </x-filament::button>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            </x-filament::section>
            @endif
        @endforeach
        </div>
    @endif
</x-filament-widgets::widget>
