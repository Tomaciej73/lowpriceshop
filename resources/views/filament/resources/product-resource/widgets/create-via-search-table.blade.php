<x-filament-widgets::widget class="fi-wi-table">
    {{ $this->table }}

    @if (count($allLeads = $this->getSearchLeads()))
        <div data-search-leads>
        @foreach (['offer', 'reference'] as $kind)
            @php($leads = array_filter($allLeads, fn ($lead) => ($lead['kind'] ?? 'offer') === $kind))
            @if (count($leads))
            <x-filament::section class="mt-6">
            <x-slot name="heading">{{ $kind === 'offer' ? __('Additional product leads') : __('Sources and product mentions') }}</x-slot>
            <x-slot name="description">{{ $kind === 'offer' ? __('These links may help you find the product. Their prices and availability are not confirmed, so they do not trigger price alerts.') : __('These pages provide context or links to stores. They are not direct store offers.') }}</x-slot>
            <ul class="divide-y divide-gray-200 dark:divide-white/10" data-lead-kind="{{ $kind }}">
                @foreach ($leads as $lead)
                    <li class="py-4 space-y-2 min-w-0" wire:key="lead-{{ hash('sha256', $lead['url']) }}">
                        <div class="flex flex-wrap gap-2 items-start justify-between">
                            <a class="font-semibold text-primary-600 dark:text-primary-400 break-words" href="{{ $lead['url'] }}" target="_blank" rel="noopener noreferrer">{{ $lead['title'] }}</a>
                            <x-filament::badge color="gray">{{ $this->leadStatus($lead['reason']) }}</x-filament::badge>
                        </div>
                        <a class="block text-sm text-gray-600 dark:text-gray-400 break-all whitespace-normal" href="{{ $lead['url'] }}" target="_blank" rel="noopener noreferrer">{{ $lead['url'] }}</a>
                        @if ($lead['snippet'])
                            <p class="text-sm text-gray-600 dark:text-gray-300 break-words">{{ $lead['snippet'] }}</p>
                        @endif
                        @if ($lead['source_url'])
                            <a class="text-sm text-primary-600 dark:text-primary-400" href="{{ $lead['source_url'] }}" target="_blank" rel="noopener noreferrer">{{ __('View the page that linked this offer') }}</a>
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
