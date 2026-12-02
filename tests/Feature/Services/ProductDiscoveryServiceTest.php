<?php

namespace Tests\Feature\Services;

use App\Services\ProductDiscoveryService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductDiscoveryServiceTest extends TestCase
{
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

        $results = resolve(ProductDiscoveryService::class)->search('Dior Sauvage Elixir 60 ml');

        $this->assertCount(1, $results);
        $this->assertSame('https://shop.example/p/1?id=1', $results->first()['url']);
        Http::assertSent(fn ($request) => $request->hasHeader('X-API-Key', 'test-key')
            && $request['countries'] === ['PL']);
    }
}
