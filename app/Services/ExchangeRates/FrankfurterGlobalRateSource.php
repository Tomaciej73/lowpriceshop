<?php

namespace App\Services\ExchangeRates;

use App\Exceptions\ExchangeRateException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class FrankfurterGlobalRateSource implements RateSource
{
    public function fetch(string $base, string $quote, CarbonInterface $start, CarbonInterface $end): array
    {
        $from = $start->toDateString();
        $to = $end->toDateString();

        try {
            $response = Http::timeout((int) config('exchange_rates.request_timeout_seconds'))->acceptJson()
                ->get(config('exchange_rates.providers.frankfurter_global'), [
                    'base' => $base, 'quotes' => $quote, 'from' => $from, 'to' => $to,
                ]);
        } catch (ConnectionException $error) {
            throw new ExchangeRateException(__('Unable to connect to Frankfurter Global.'), previous: $error);
        }

        if (! $response->successful()) {
            throw new ExchangeRateException(in_array($response->status(), [404, 422], true)
                ? __('Frankfurter does not publish rates for :base/:quote', ['base' => $base, 'quote' => $quote])
                : __('Frankfurter returned HTTP :status', ['status' => $response->status()]));
        }

        $rates = [];
        foreach ((array) $response->json() as $row) {
            $date = data_get($row, 'date');
            $rate = data_get($row, 'rate');
            if (data_get($row, 'base') === $base && data_get($row, 'quote') === $quote
                && is_string($date) && $date >= $from && $date <= $to
                && is_numeric($rate) && is_finite((float) $rate) && $rate > 0) {
                $rates[$date] = (float) $rate;
            }
        }
        ksort($rates);

        return $rates;
    }
}
