<?php

namespace App\Services\ExchangeRates;

use App\Exceptions\ExchangeRateException;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class NbpRateSource implements RateSource
{
    // Both NBP tables publish PLN per unit. Their API accepts 93 dates per request.
    private const string REFERENCE_CURRENCY = 'PLN';

    private const int MAX_DAYS = 93;

    public function fetch(string $base, string $quote, CarbonInterface $start, CarbonInterface $end): array
    {
        $baseRates = $base === self::REFERENCE_CURRENCY ? [] : $this->fetchPlnRates($base, $start, $end);
        if ($quote === self::REFERENCE_CURRENCY) {
            return $baseRates;
        }

        $quoteRates = $this->fetchPlnRates($quote, $start, $end);
        if ($base === self::REFERENCE_CURRENCY) {
            return array_map(fn (float $rate): float => 1 / $rate, $quoteRates);
        }

        $rates = [];
        foreach (array_intersect_key($baseRates, $quoteRates) as $date => $baseRate) {
            $rates[$date] = $baseRate / $quoteRates[$date];
        }

        return $rates;
    }

    /** @return array<string, float> */
    private function fetchPlnRates(string $currency, CarbonInterface $start, CarbonInterface $end): array
    {
        $endpoint = rtrim((string) config('exchange_rates.providers.nbp'), '/');
        foreach (['a', 'b'] as $table) {
            $rates = [];
            for ($from = $start->copy(); $from->lte($end); $from = $to->copy()->addDay()) {
                $to = $from->copy()->addDays(self::MAX_DAYS - 1)->min($end);
                try {
                    $response = Http::timeout((int) config('exchange_rates.request_timeout_seconds'))->acceptJson()
                        ->get($endpoint.'/'.$table.'/'.strtolower($currency).'/'.$from->toDateString().'/'.$to->toDateString().'/');
                } catch (ConnectionException $error) {
                    throw new ExchangeRateException(__('Unable to connect to NBP.'), previous: $error);
                }

                if ($response->status() === 404) {
                    continue;
                }
                if (! $response->successful()) {
                    throw new ExchangeRateException(__('NBP returned HTTP :status', ['status' => $response->status()]));
                }

                foreach ((array) $response->json('rates', []) as $row) {
                    $date = data_get($row, 'effectiveDate');
                    $rate = data_get($row, 'mid');
                    if (is_string($date) && $date >= $from->toDateString() && $date <= $to->toDateString()
                        && is_numeric($rate) && is_finite((float) $rate) && $rate > 0) {
                        $rates[$date] = (float) $rate;
                    }
                }
            }
            if ($rates !== []) {
                ksort($rates);

                return $rates;
            }
        }

        return [];
    }
}
