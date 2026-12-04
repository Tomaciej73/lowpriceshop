<x-filament-widgets::widget class="fi-wi-table">
    {{ $this->table }}

    @if (count($leads = $this->getSearchLeads()))
        <x-filament::section class="mt-6">
            <x-slot name="heading">{{ __('Additional product leads') }}</x-slot>
            <x-slot name="description">{{ __('These links may help you find the product. Their prices and availability are not confirmed, so they do not trigger price alerts.') }}</x-slot>
            <ul class="divide-y divide-gray-200 dark:divide-white/10" data-search-leads>
                @foreach ($leads as $lead)
                    <li class="py-4 space-y-2 min-w-0" wire:key="lead-{{ hash('sha256', $lead['url']) }}">
                        <div class="flex flex-wrap gap-2 items-start justify-between">
                            <a class="font-semibold text-primary-600 dark:text-primary-400 break-words" href="{{ $lead['url'] }}" target="_blank" rel="noopener noreferrer">{{ $lead['title'] }}</a>
                            <x-filament::badge color="gray">{{ $this->leadStatus($lead['reason']) }}</x-filament::badge>
                        </div>
                        <p class="text-sm text-gray-500 dark:text-gray-400 break-all">{{ parse_url($lead['url'], PHP_URL_HOST) }}</p>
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
</x-filament-widgets::widget>
