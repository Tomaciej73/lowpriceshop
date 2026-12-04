<section class="pb-panel" aria-labelledby="pb-attention" wire:key="section-needs_attention">
    @if ($count > 0)
    <button
        type="button"
        class="pb-dash-panel__head pb-dash-panel__toggle"
        wire:click="togglePanel('needs_attention')"
        aria-expanded="{{ $expanded ? 'true' : 'false' }}"
        aria-controls="pb-attention-rows"
    >
    @else
    <div class="pb-dash-panel__head">
    @endif
        <span>
            <span @class(['pb-dash-panel__eyebrow', 'pb-dash-panel__eyebrow--health' => $count > 0, 'pb-dash-panel__eyebrow--good' => $count === 0])>
                <x-filament::icon :icon="$count > 0 ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-check-circle'" class="h-4 w-4" />{{ $count > 0 ? __('Needs attention') : __('Monitoring status') }}
            </span>
            <span id="pb-attention" class="pb-dash-panel__title pb-dash-panel__title--sm">
                @if ($count > 0)
                    {{ trans_choice(':count listing failed its last check|:count listings failed their last check', $count, ['count' => $count]) }}
                @else
                    {{ __('Every listing checked fine') }}
                @endif
            </span>
        </span>
        @if ($rows !== [])
            <x-filament::icon icon="heroicon-m-chevron-down" @class(['pb-dash-panel__chevron h-5 w-5', 'is-open' => $expanded]) />
        @endif
    @if ($count > 0)
    </button>
    @else
    </div>
    @endif
    @if ($expanded && $rows !== [])
        <div id="pb-attention-rows">
            @foreach ($rows as $index => $row)
                <a href="{{ $row['url'] }}" class="pb-dash-row" wire:key="attention-{{ $index }}">
                    <span class="pb-dash-row__dot" aria-hidden="true"></span>
                    <span class="pb-dash-row__text">
                        <span class="pb-dash-row__title">{{ $row['title'] }}</span>
                        <span class="pb-dash-row__detail">{{ $row['store'] }} · {{ $row['detail'] }}</span>
                    </span>
                    <span class="pb-btn-neutral">{{ __('Fix') }}</span>
                </a>
            @endforeach
        </div>
    @endif
</section>
