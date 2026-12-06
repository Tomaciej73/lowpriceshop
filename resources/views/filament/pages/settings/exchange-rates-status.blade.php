@php
    /** @var \App\Services\CurrencyConverter $converter */
    $target = $converter->targetCurrency();
    $isRemote = $converter->provider()->isRemote();
    $rows = $converter->status();
@endphp
<div class="text-sm">
    @if (! $isRemote && ($stale = $converter->staleManualRates()))
        <p class="mb-2 text-danger-600 dark:text-danger-400">
            @foreach ($stale as $currency => $enteredFor)
                {{ __('The :currency rate was entered for :old. Enter it again in :target.', ['currency' => $currency, 'old' => $enteredFor, 'target' => $target]) }}<br>
            @endforeach
        </p>
    @endif
    @if (! $converter->needsRates())
        <p class="text-gray-500 dark:text-gray-400">{{ __('Save your settings to see the rates in use.') }}</p>
    @elseif (empty($rows))
        <p class="text-gray-500 dark:text-gray-400">
            {{ __('All currencies in use match the base currency :currency.', ['currency' => $target]) }}
        </p>
    @else
        <p class="mb-3 text-gray-500 dark:text-gray-400">
            {{ __('Rates from :source use :currency as the base.', ['source' => $converter->provider()->getLabel(), 'currency' => $target]) }}
        </p>
        <div class="overflow-x-auto" tabindex="0" role="region" aria-label="{{ __('Exchange rates in use') }}">
        <table class="w-full text-left">
            <thead class="text-gray-500 dark:text-gray-400">
                <tr>
                    <th class="py-1 pr-4 font-medium">{{ __('Currency') }}</th>
                    <th class="py-1 pr-4 font-medium">{{ __('Rate') }}</th>
                    @if ($isRemote)
                        <th class="py-1 pr-4 font-medium">{{ __('Rate date') }}</th>
                        <th class="py-1 pr-4 font-medium">{{ __('Last checked') }}</th>
                        <th class="py-1 font-medium">{{ __('Stored daily rates') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-2 pr-4 font-medium">
                            {{ $row['currency'] }}
                            <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $row['store_names'] === [] ? __('Offers or account preferences') : implode(', ', $row['store_names']) }}</span>
                        </td>
                        <td class="py-1 pr-4">
                            @if ($row['rate'] === null)
                                <span class="text-danger-600 dark:text-danger-400">
                                    {{ $isRemote ? __('No rates yet, prices are not converted') : __('No rate set, prices are not converted') }}
                                </span>
                            @else
                                1 {{ $row['currency'] }} = {{ rtrim(rtrim(number_format($row['rate'], 6, '.', ''), '0'), '.') }} {{ $target }}
                            @endif
                        </td>
                        @if ($isRemote)
                            <td class="py-1 pr-4 whitespace-nowrap">{{ $row['date'] ?? '-' }}</td>
                            <td class="py-1 pr-4">
                                <span class="whitespace-nowrap">{{ $row['checked_at'] ? \Carbon\Carbon::parse($row['checked_at'])->timezone(config('app.timezone'))->format('Y-m-d H:i:s') : __('No check recorded') }}</span>
                                @if ($row['fetch_error'])
                                    <span class="block text-xs text-danger-600 dark:text-danger-400">{{ __('The last check failed. Any previously saved rates remain in use.') }}</span>
                                @endif
                            </td>
                            <td class="py-1">{{ $row['days'] }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
        @if ($isRemote)
            <p class="mt-2 text-gray-500 dark:text-gray-400">
                {{ __('Automatic checks: :schedule.', ['schedule' => \App\Services\Helpers\ScheduleHelper::parseCronExpression(config('exchange_rates.refresh_schedule'))]) }}
                {{ __('The rate date is the publication date. Reference rates may stay unchanged between checks, especially on weekends and holidays.') }}
            </p>
            <p class="mt-2 text-gray-500 dark:text-gray-400">
                {{ __('Stored daily rates is the number of dates in the rate history, not the refresh interval. Prices older than the history use the oldest available rate.') }}
            </p>
        @endif
    @endif
</div>
