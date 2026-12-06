@php
    $searchLogKey = $searchQuery.':'.count($progressLog).':'.data_get(collect($progressLog)->last(), 'timestamp').':'.($isComplete ? $isComplete : 'not complete');
    $resultsKey = $searchQuery.':'.count($progressLog).($isComplete ? $isComplete : 'not complete');
    $savedSearches = $this->savedSearches();
    $savedSearch = $savedSearches->firstWhere('id', $savedSearchId) ?? $savedSearches->first();
    $showCurrentResults = $this->showCurrentResults();
@endphp
<x-filament-widgets::widget>

    @if (! $product)
        <h3 class="fi-header-heading my-6 text-2xl font-bold tracking-tight text-gray-950 dark:text-white" id="searchHeading">
            {{ __('Or search for a product') }}
        </h3>
    @endif

    @if (! $product || $this->canView())
        <x-filament-panels::form
            id="form"
            :wire:key="$this->getId() . '.forms.' . $this->getFormStatePath()"
            wire:submit="save"
        >
            {{ $this->form }}
        </x-filament-panels::form>
    @endif

    <div @class(['mt-6 space-y-4', 'min-h-96' => ! $product])>

        @if ($showLog)
            <div @unless($isComplete) wire:poll.visible.2s="refreshProgress" @endunless x-init="window.document.getElementById('searchHeading')?.scrollIntoView({behavior: 'smooth'})">
                <livewire:search-log :messages="$progressLog" :complete="(bool) $isComplete" wire:key="{{ $searchLogKey }}" />
            </div>
        @endif

        @if ($savedSearches->count() > 1 || ($savedSearch && $showCurrentResults))
            <div class="max-w-md">
                <label for="saved-product-search-{{ $this->getId() }}" class="mb-1.5 block text-sm font-medium">{{ __('Previous searches') }}</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="saved-product-search-{{ $this->getId() }}" wire:model.live="savedSearchId">
                        <option value="">{{ __('Latest results') }}</option>
                        @foreach ($savedSearches as $search)
                            <option value="{{ $search->id }}">{{ $search->created_at->format('Y-m-d H:i') }} · {{ \Illuminate\Support\Str::limit($search->query, 70) }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        @if ($showCurrentResults)
            <div wire:key="{{ $resultsKey }}" wire:loading.delay.longer.class="opacity-10" class="mt-6" x-init="window.document.getElementById('searchHeading')?.scrollIntoView({behavior: 'smooth'})">
                @livewire(\App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable::class, [
                    'searchQuery' => $searchQuery,
                    'filters' => $filters,
                    'product' => $product,
                ])
            </div>
        @elseif ($savedSearch)
            @include('filament.resources.product-resource.widgets.saved-product-search', ['savedSearch' => $savedSearch])
        @elseif ($product && ! $showLog)
            <x-filament::section :heading="__('No saved searches yet')">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $this->canView() ? __('Start a search to find offers and save them here.') : __('Product search is currently unavailable.') }}</p>
            </x-filament::section>
        @endif

    </div>

</x-filament-widgets::widget>
