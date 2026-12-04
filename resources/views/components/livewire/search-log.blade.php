@php
    use Carbon\Carbon;
    $messageList = collect($messages)->reverse()->values();
    $headline = $messageList->first();
    $detailsId = 'search-progress-'.$this->getId();
@endphp
<div data-search-progress x-data="{ expanded: @js(empty($complete)) }">
    <section class="fi-section my-6 rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        @if ($headline)
            <header class="fi-section-header flex items-start gap-3 px-6 py-4">
                @if($complete)
                    @php
                        $isWarning = data_get($headline, 'data.icon') === \App\Enums\Icons::Warning->value;
                    @endphp
                    <x-filament::icon
                        :icon="$isWarning ? \App\Enums\Icons::Warning->value : 'heroicon-o-check-circle'"
                        class="h-6 w-6 shrink-0"
                        @style([
                            'color: rgb(var(--warning-500))' => $isWarning,
                            'color: rgb(var(--success-500))' => ! $isWarning,
                        ])
                    />
                @else
                    <x-filament::loading-indicator class="h-6 w-6 shrink-0"/>
                @endif
                <div class="flex-1 min-w-0">
                    <h3 class="font-semibold break-words whitespace-normal">{{ \App\Services\Localization\UiMessage::render($headline) }}</h3>
                    @if (is_string(data_get($headline, 'data.subtitle')) && filter_var(data_get($headline, 'data.subtitle'), FILTER_VALIDATE_URL) && \App\Services\OfferUrl::isPage(data_get($headline, 'data.subtitle')))
                        <a class="block mt-1 text-sm text-primary-600 dark:text-primary-400 break-all whitespace-normal" href="{{ data_get($headline, 'data.subtitle') }}" target="_blank" rel="noopener noreferrer">{{ data_get($headline, 'data.subtitle') }}</a>
                    @endif
                </div>
                <x-filament::icon-button
                    color="gray" icon="heroicon-m-chevron-down"
                    :label="__('Search details')" aria-controls="{{ $detailsId }}"
                    x-bind:aria-expanded="expanded.toString()"
                    x-bind:class="{ 'rotate-180': expanded }"
                    x-on:click="expanded = ! expanded"
                />
            </header>
        @endif
        <div id="{{ $detailsId }}" x-show="expanded" x-cloak class="border-t border-gray-200 dark:border-white/10 px-6 py-4">
            @foreach($messageList->slice(1) as $idx => $log)
                @php
                    $previousTimestamp = $messageList[$idx - 1]['timestamp'] ?? null;
                    $duration = $previousTimestamp && isset($log['timestamp'])
                        ? __(':seconds s', ['seconds' => \Illuminate\Support\Number::format(Carbon::parse($log['timestamp'])->diffInSeconds($previousTimestamp), maxPrecision: 1, locale: app()->getLocale())])
                        : null;
                    $icon = data_get($log, 'data.icon', 'heroicon-o-check-circle');
                @endphp
                <div
                    class="text-sm text-gray-500 dark:text-gray-300 flex md:items-center py-3 md:py-1 border-t border-gray-300 dark:border-gray-800 first:border-t-0">
                    <x-filament::icon
                        :icon="$icon"
                        class="w-5 h-5 min-w-4 mr-2"
                        @style([
                            'color: rgb(var(--success-500))' => $icon === \App\Enums\Icons::Success->value,
                            'color: rgb(var(--warning-500))' => $icon === \App\Enums\Icons::Warning->value,
                            'color: rgb(var(--info-500))' => $icon === \App\Enums\Icons::Database->value,
                        ])
                    />
                    <div class="flex flex-col md:flex-row md:justify-between gap-2 flex-1 min-w-0">
                        <div class="md:flex-1 min-w-0">
                            <div class="break-words whitespace-normal">{{ \App\Services\Localization\UiMessage::render($log) }}</div>
                            @if (is_string(data_get($log, 'data.subtitle')) && filter_var(data_get($log, 'data.subtitle'), FILTER_VALIDATE_URL) && \App\Services\OfferUrl::isPage(data_get($log, 'data.subtitle')))
                                <a class="block break-all whitespace-normal text-primary-600 dark:text-primary-400" href="{{ data_get($log, 'data.subtitle') }}" target="_blank" rel="noopener noreferrer">{{ data_get($log, 'data.subtitle') }}</a>
                            @endif
                        </div>
                        @if(isset($log['timestamp']))
                            <div class="md:ml-auto text-xs font-normal text-gray-600 dark:text-gray-400">
                                {{ $duration }}
                            </div>
                        @endif
                    </div>

                </div>
            @endforeach
        </div>
    </section>
</div>
