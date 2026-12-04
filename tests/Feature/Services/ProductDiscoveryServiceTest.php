<?php

namespace Tests\Feature\Services;

use App\Services\ProductDiscoveryService;
use App\Services\SearchPreferences;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ProductDiscoveryServiceTest extends TestCase
{
    public function test_global_search_passes_the_primary_market_and_interleaves_foreign_candidates(): void
    {
        config(['services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test',
            'api_key' => 'fixture-key', 'countries' => 'ALL', 'primary_country' => 'PL', 'max_results' => 10, 'timeout' => 5]]);
        $offer = fn ($country, $id) => ['title' => 'Smartmi Humidifier 3 Lite', 'url' => 'https://'.$country.'.example.test/p/'.$id];
        Http::fake(['discovery.example.test/*' => Http::response(['total_results' => 4, 'providers' => [],
            'countries' => [
                ['country_code' => 'PL', 'results' => [$offer('pl', 1), $offer('pl', 2), $offer('pl', 3)]],
                ['country_code' => 'DE', 'results' => [$offer('de', 1)]],
            ]])]);

        $results = resolve(ProductDiscoveryService::class)->search('Smartmi Humidifier 3 Lite', new SearchPreferences(['countries' => ['ALL'], 'primary_country' => 'PL']));
        Http::assertSent(fn ($request) => $request['countries'] === ['ALL'] && $request['primary_country'] === 'PL');
        $this->assertSame(['https://pl.example.test/p/1', 'https://de.example.test/p/1',
            'https://pl.example.test/p/2', 'https://pl.example.test/p/3'], $results->pluck('url')->all());
    }

    public function test_configured_countries_are_explicit_and_deduplicated_in_order(): void
    {
        config(['services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test',
            'api_key' => 'fixture-key', 'countries' => 'pl, DE,PL', 'max_results' => 10, 'timeout' => 5]]);
        Http::fake(['discovery.example.test/*' => Http::response(['countries' => [], 'total_results' => 0, 'providers' => []])]);

        resolve(ProductDiscoveryService::class)->search('Fixture product', new SearchPreferences(['countries' => ['pl', 'DE', 'PL']]));

        Http::assertSent(fn ($request) => $request['countries'] === ['PL', 'DE']);
    }

    public function test_captcha_is_logged_as_unavailable_rather_than_no_matching_products(): void
    {
        Log::spy();
        config(['services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test',
            'api_key' => 'fixture-key', 'countries' => 'PL', 'max_results' => 10, 'timeout' => 5]]);
        Http::fake(['discovery.example.test/*' => Http::response(['countries' => [], 'total_results' => 0,
            'providers' => [['provider' => 'playwright', 'country' => 'PL', 'status' => 'captcha']]])]);

        $service = resolve(ProductDiscoveryService::class);
        $this->assertCount(0, $service->search('Fixture product', new SearchPreferences(['countries' => ['PL']])));
        $this->assertSame('captcha', $service->diagnostics[0]['status']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) =>
            str_contains($message, 'Nie oznacza to braku ofert') && $context['status'] === 'unavailable'
            && $context['countries'] === ['PL']);
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($message) => str_contains($message, 'zwróciło 0 ofert')), \Mockery::any()]);
    }

    public function test_filters_variants_and_normalizes_offer_urls(): void
    {
        config()->set('services.discovery', [
            'enabled' => true,
            'base_url' => 'https://discovery.example.test',
            'api_key' => 'test-key',
            'countries' => 'PL',
            'max_results' => 10,
            'timeout' => 5,
        ]);

        Http::fake(['discovery.example.test/*' => Http::response([
            'countries' => [[
                'country_code' => 'PL',
                'results' => [
                    ['title' => 'Dior Sauvage Elixir 60 ml', 'url' => 'https://shop.example/p/1?utm_source=google&id=1', 'store_name' => 'Shop'],
                    ['title' => 'Dior Sauvage Elixir 100 ml', 'url' => 'https://shop.example/p/2', 'store_name' => 'Shop'],
                    ['title' => 'Dior Sauvage Elixir 60 ml', 'url' => 'https://www.google.com/aclk?id=3', 'store_name' => 'Shop'],
                ],
            ]],
        ])]);

        $results = resolve(ProductDiscoveryService::class)->search('Dior Sauvage Elixir 60 ml', new SearchPreferences(['countries' => ['PL']]));

        $this->assertCount(1, $results);
        $this->assertSame('https://shop.example/p/1?id=1', $results->first()['url']);
        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'test-key')
            && $request['countries'] === ['PL']);
    }

    public function test_discovery_preserves_product_parameters_and_rejects_image_urls(): void
    {
        config()->set('services.discovery', ['enabled' => true, 'base_url' => 'https://discovery.example.test',
            'api_key' => 'fixture-key', 'max_results' => 10, 'timeout' => 5]);
        $url = 'https://shop.example.test/p/Smartmi-3-Lite?ref=HU519001EU&color=white&utm_source=google';
        Http::fake(['discovery.example.test/*' => Http::response(['countries' => [['country_code' => 'PL', 'results' => [
            ['title' => 'Smartmi Humidifier 3 Lite', 'url' => $url],
            ['title' => 'Smartmi Humidifier 3 Lite', 'url' => 'https://images.example.test/Smartmi-3-Lite.jpg'],
        ]]]])]);
        $results = resolve(ProductDiscoveryService::class)->search('Smartmi Humidifier 3 Lite', new SearchPreferences(['countries' => ['PL']]));
        $this->assertSame(['https://shop.example.test/p/Smartmi-3-Lite?ref=HU519001EU&color=white'], $results->pluck('url')->all());
    }
}
