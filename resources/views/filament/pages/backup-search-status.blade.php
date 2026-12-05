<div class="space-y-4">
    @if (collect($providers)->every(fn (array $provider): bool => ! in_array($provider['status'], ['ok', 'unchecked'], true)))
        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Both backup search sources are off') }}</p>
    @endif

    <dl class="grid gap-4 sm:grid-cols-2">
        @foreach ($providers as $name => $provider)
            @php
                $status = $provider['status'];
                $enabled = in_array($status, ['ok', 'unchecked'], true);
                $label = match ($status) {
                    'ok' => __('Available when needed'),
                    'unchecked' => __('Waiting for the first backup search'),
                    'not_configured' => __('Missing API configuration'),
                    'disabled' => __('Monthly request limit set to zero'),
                    'quota_exhausted' => __('Free quota used up'),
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
                        <p>{{ $name === 'brave'
                            ? __('Cenowiec requests remaining :remaining / :limit', $provider)
                            : __('Tavily credits remaining at last check :remaining / :limit', $provider) }}</p>
                    @endif
                    @if ($provider['retry_at'] !== null)
                        <p>{{ __('Next search possible from :date', [
                            'date' => \Illuminate\Support\Carbon::createFromTimestamp($provider['retry_at'], config('app.timezone'))->format('Y-m-d H:i T'),
                        ]) }}</p>
                    @endif
                </dd>
            </div>
        @endforeach
    </dl>
</div>
