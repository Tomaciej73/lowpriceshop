@if ($record->auto_discovery_enabled)
    <x-filament::section :heading="__('Internet monitoring')" class="mb-4">
        <div class="grid gap-4 text-sm sm:grid-cols-3">
            <div>
                <p class="font-semibold">{{ __('Search phrase or EAN') }}</p>
                <p class="break-words">{{ $record->discovery_query ?: $record->title }}</p>
                <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('Search interval: :interval', ['interval' => \Carbon\CarbonInterval::seconds(\App\Services\ProductOfferMonitor::interval($record))->cascade()->forHumans()]) }}</p>
            </div>
            <div>
                <p class="font-semibold">{{ $record->paused ? __('Paused') : \App\Services\ProductOfferMonitor::statusLabel($record->last_discovery_status) }}</p>
                @if ($record->last_discovery_at)
                    <p>{{ __('Checked :ago', ['ago' => $record->last_discovery_at->diffForHumans()]) }}</p>
                @endif
                @if ($record->discovery_summary)
                    <p>{{ __('Verified offers: :found; new tracked offers: :added.', ['found' => $record->discovery_summary['verified'] ?? 0, 'added' => $record->discovery_summary['added'] ?? 0]) }}</p>
                @endif
            </div>
            <div>
                <p class="font-semibold">{{ __('Next offer search') }}</p>
                <p>{{ $record->paused ? __('Paused') : ($record->next_discovery_at?->diffForHumans(['parts' => 2]) ?? __('Waiting for the first automatic search')) }}</p>
                <p class="mt-1 text-gray-600 dark:text-gray-400">{{ __('New stores are added automatically after verifying the product, price and availability.') }}</p>
            </div>
        </div>
    </x-filament::section>
@endif
