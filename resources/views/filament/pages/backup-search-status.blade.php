<div
    class="space-y-4"
    x-data="{
        now: Math.floor(Date.now() / 1000),
        timer: null,
        days: new Intl.NumberFormat(@js(str_replace('_', '-', app()->getLocale())), { style: 'unit', unit: 'day', unitDisplay: 'short' }),
        init() {
            if (this.$el.querySelector('time[data-quota-renewal]')) {
                this.timer = setInterval(() => { this.now = Math.floor(Date.now() / 1000); }, 1000);
            }
        },
        destroy() {
            clearInterval(this.timer);
        },
        renewalText(timestamp, label) {
            const remaining = timestamp - this.now;
            if (remaining <= 0) {
                return @js(__('Quota renewal time reached'));
            }

            const days = Math.floor(remaining / 86400);
            const hours = Math.floor(remaining / 3600) % 24;
            const minutes = Math.floor(remaining / 60) % 60;
            const seconds = remaining % 60;
            const clock = [hours, minutes, seconds].map(value => String(value).padStart(2, '0')).join(':');

            return label.replace(':time', days > 0 ? this.days.format(days) + ' ' + clock : clock);
        },
    }"
>
    @if (collect($providers)->every(fn (array $provider): bool => ! in_array($provider['status'], ['ok', 'unchecked'], true)))
        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('No backup search source is currently available') }}</p>
    @endif

    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($providers as $name => $provider)
            @php
                $status = $provider['status'];
                $enabled = in_array($status, ['ok', 'unchecked'], true);
                $label = match ($status) {
                    'ok' => __('Available when needed'),
                    'unchecked' => __('Waiting for the first backup search'),
                    'not_configured' => __('Missing API configuration'),
                    'disabled' => __('Monthly request limit set to zero'),
                    'quota_exhausted' => $name === 'grok' ? __('Monthly request limit reached') : __('Free quota used up'),
                    'requires_free_plan' => __('Tavily backup search requires the free plan with pay-as-you-go disabled'),
                    'rate_limited' => __('Temporary request rate limit'),
                    default => __('Provider temporarily unavailable'),
                };
            @endphp

            <div class="space-y-1">
                <dt class="flex items-center gap-2 text-sm font-medium">
                    {{ ucfirst($name) }}
                    <x-filament::badge :color="$enabled ? 'success' : 'gray'">{{ $enabled ? 'ON' : 'OFF' }}</x-filament::badge>
                </dt>
                <dd class="space-y-1 text-sm text-gray-600 dark:text-gray-400">
                    <p>{{ $label }}</p>
                    @if (in_array($status, ['ok', 'unchecked', 'quota_exhausted'], true) && $provider['limit'] !== null && $provider['remaining'] !== null)
                        <p>{{ $name === 'tavily'
                            ? __('Tavily credits remaining at last check :remaining / :limit', $provider)
                            : __('Cenowiec requests remaining :remaining / :limit', $provider) }}</p>
                    @endif
                    @if ($provider['renewal_at'] !== null)
                        @php
                            $renewal = \Illuminate\Support\Carbon::createFromTimestamp($provider['renewal_at'], config('app.timezone'));
                            $renewalLabel = $name === 'tavily'
                                ? __('Estimated quota renewal in :time')
                                : __('Quota renews in :time');
                            $duration = $renewal->locale(app()->getLocale())->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE, parts: 2);
                        @endphp
                        <p>
                            <time
                                class="tabular-nums"
                                data-quota-renewal
                                datetime="{{ $renewal->toIso8601String() }}"
                                x-text="renewalText({{ $provider['renewal_at'] }}, @js($renewalLabel))"
                            >{{ str_replace(':time', $duration, $renewalLabel) }}</time>
                            <span>({{ $renewal->format($name === 'tavily' ? 'Y-m-d' : 'Y-m-d H:i T') }})</span>
                        </p>
                    @endif
                    @if ($provider['retry_at'] !== null && (int) $provider['retry_at'] !== $provider['renewal_at'])
                        <p>{{ __('Next search possible from :date', [
                            'date' => \Illuminate\Support\Carbon::createFromTimestamp($provider['retry_at'], config('app.timezone'))->format('Y-m-d H:i T'),
                        ]) }}</p>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
</div>
