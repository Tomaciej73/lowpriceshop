<?php

namespace Tests\Feature\Services;

use App\Exceptions\ExchangeRateException;
use App\Services\ExchangeRates\FrankfurterGlobalRateSource;
use App\Services\ExchangeRates\FrankfurterRateSource;
use App\Services\ExchangeRates\NbpRateSource;
use App\Services\ExchangeRates\YahooFinanceRateSource;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateSourcesTest extends TestCase
{
    public function test_frankfurter_returns_rates_keyed_by_date(): void
    {
        Http::fake([
            FrankfurterRateSource::BASE_URL.'/*' => Http::response([
                'amount' => 1.0,
                'base' => 'USD',
                'start_date' => '2026-11-10',
                'end_date' => '2026-11-13',
                'rates' => [
                    '2026-11-11' => ['CAD' => 1.4235],
                    '2026-11-10' => ['CAD' => 1.4136],
                    '2026-11-12' => ['CAD' => null],
                ],
            ]),
        ]);

        $rates = (new FrankfurterRateSource)->fetch('USD', 'CAD', Carbon::parse('2026-11-10'), Carbon::parse('2026-11-14'));

        $this->assertSame(['2026-11-10' => 1.4136, '2026-11-11' => 1.4235], $rates);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), FrankfurterRateSource::BASE_URL.'/2026-11-10..2026-11-14?')
            && $request['base'] === 'USD'
            && $request['symbols'] === 'CAD');
    }

    public function test_frankfurter_throws_on_an_error_response(): void
    {
        Http::fake([FrankfurterRateSource::BASE_URL.'/*' => Http::response('', 500)]);

        $this->expectException(ExchangeRateException::class);
        $this->expectExceptionMessage('HTTP 500');

        (new FrankfurterRateSource)->fetch('USD', 'CAD', now()->subDay(), now());
    }

    public function test_yahoo_returns_daily_closes_keyed_by_date(): void
    {
        Http::fake([
            YahooFinanceRateSource::BASE_URL.'*' => Http::response([
                'chart' => [
                    'result' => [[
                        'meta' => ['currency' => 'CAD', 'symbol' => 'USDCAD=X', 'exchangeTimezoneName' => 'Europe/London'],
                        'timestamp' => [1762732800, 1762819200, 1762905600],
                        'indicators' => ['quote' => [['close' => [1.404379963874817, null, 1.4015799760818481]]]],
                    ]],
                    'error' => null,
                ],
            ]),
        ]);

        $rates = (new YahooFinanceRateSource)->fetch('usd', 'cad', Carbon::parse('2025-11-10'), Carbon::parse('2025-11-12'));

        $this->assertSame(['2025-11-10' => 1.4043799639, '2025-11-12' => 1.4015799761], $rates);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), YahooFinanceRateSource::BASE_URL.'USDCAD=X?')
            && $request['interval'] === '1d'
            && $request->hasHeader('User-Agent'));
    }

    public function test_frankfurter_global_returns_the_selected_pair_from_its_wider_catalogue(): void
    {
        $endpoint = config('exchange_rates.providers.frankfurter_global');
        Http::preventStrayRequests();
        Http::fake([$endpoint.'*' => Http::response([
            ['base' => 'VND', 'quote' => 'PLN', 'date' => '2026-12-03', 'rate' => 0.000156],
            ['base' => 'RUB', 'quote' => 'PLN', 'date' => '2026-12-03', 'rate' => 0.049],
        ])]);

        $rates = (new FrankfurterGlobalRateSource)->fetch('VND', 'PLN', Carbon::parse('2026-12-01'), Carbon::parse('2026-12-04'));

        $this->assertSame(['2026-12-03' => 0.000156], $rates);
        Http::assertSent(fn (Request $request): bool => $request['base'] === 'VND' && $request['quotes'] === 'PLN' && $request['from'] === '2026-12-01');
    }

    public function test_nbp_uses_table_b_when_the_currency_is_missing_from_table_a(): void
    {
        $endpoint = config('exchange_rates.providers.nbp');
        Http::preventStrayRequests();
        Http::fake([
            $endpoint.'/a/vnd/*' => Http::response('', 404),
            $endpoint.'/b/vnd/*' => Http::response(['rates' => [['effectiveDate' => '2026-12-02', 'mid' => 0.00015585]]]),
            $endpoint.'/a/eur/*' => Http::response(['rates' => [
                ['effectiveDate' => '2026-12-02', 'mid' => 4.45],
                ['effectiveDate' => '2026-12-03', 'mid' => 4.43],
            ]]),
        ]);

        $rates = (new NbpRateSource)->fetch('VND', 'EUR', Carbon::parse('2026-12-01'), Carbon::parse('2026-12-05'));
        $this->assertSame(['2026-12-02' => 0.00015585 / 4.45], $rates);
        Http::assertSentCount(3);
    }

    public function test_nbp_splits_long_history_into_supported_date_ranges(): void
    {
        $endpoint = config('exchange_rates.providers.nbp');
        Http::preventStrayRequests();
        Http::fake([
            $endpoint.'/a/eur/2026-01-01/2026-04-03/' => Http::response(['rates' => [['effectiveDate' => '2026-04-03', 'mid' => 4.5]]]),
            $endpoint.'/a/eur/2026-04-04/2026-04-05/' => Http::response('', 404),
        ]);

        $rates = (new NbpRateSource)->fetch('PLN', 'EUR', Carbon::parse('2026-01-01'), Carbon::parse('2026-04-05'));

        $this->assertSame(['2026-04-03' => 1 / 4.5], $rates);
        Http::assertSentCount(2);
    }

    public function test_yahoo_throws_when_it_returns_no_data(): void
    {
        Http::fake([
            YahooFinanceRateSource::BASE_URL.'*' => Http::response([
                'chart' => ['result' => null, 'error' => ['code' => 'Not Found', 'description' => 'No data found, symbol may be delisted']],
            ]),
        ]);

        $this->expectException(ExchangeRateException::class);
        $this->expectExceptionMessage('symbol may be delisted');

        (new YahooFinanceRateSource)->fetch('USD', 'XYZ', now()->subDay(), now());
    }
}
