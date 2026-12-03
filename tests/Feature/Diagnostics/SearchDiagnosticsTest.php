<?php

namespace Tests\Feature\Diagnostics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test', 'api_key' => 'secret-key', 'countries' => 'PL', 'timeout' => 50, 'search_timeout' => 40],
            'services.searxng' => ['enabled' => true, 'url' => 'https://searx.example.test/search', 'timeout' => 15],
            'cenowiec.scraper_api_url' => 'https://scraper.example.test',
        ]);
        Http::preventStrayRequests();
    }

    public function test_default_diagnosis_is_read_only_and_does_not_run_provider_searches(): void
    {
        Http::fake(['*' => Http::response(['backend' => 'playwright', 'serper_configured' => false, 'serpapi_configured' => false])]);
        $this->artisan('cenowiec:diagnose-search')->expectsOutputToContain('Chromium korzysta bezpośrednio z Google')->assertSuccessful();
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/search'));
    }

    public function test_query_diagnosis_distinguishes_captcha_from_working_searxng_results(): void
    {
        Http::fake([
            'discovery.example.test/api/v1/search' => Http::response(['total_results' => 0, 'countries' => [], 'providers' => [['provider' => 'playwright', 'status' => 'captcha']]]),
            'searx.example.test/*' => Http::response(['results' => [['title' => 'Telefon']]]),
            '*' => Http::response(['backend' => 'playwright']),
        ]);
        $this->artisan('cenowiec:diagnose-search', ['--query' => 'Telefon'])
            ->expectsOutputToContain('CAPTCHA')->expectsOutputToContain('SearXNG — wyniki: 1')->assertFailed();
    }

    public function test_an_old_discovery_image_gets_a_specific_rebuild_hint(): void
    {
        Http::fake(['discovery.example.test/api/v1/status' => Http::response([], 404), '*' => Http::response(['status' => 'ok'])]);
        $this->artisan('cenowiec:diagnose-search')->expectsOutputToContain('Przebuduj obraz discovery')->assertFailed();
    }

    public function test_diagnostic_urls_do_not_expose_embedded_passwords_or_query_keys(): void
    {
        config(['services.discovery.base_url' => 'https://user:URL_SECRET@discovery.example.test/path?api_key=QUERY_SECRET']);
        Http::fake(['*' => Http::response(['backend' => 'serper'])]);
        $this->artisan('cenowiec:diagnose-search')
            ->doesntExpectOutputToContain('URL_SECRET')->doesntExpectOutputToContain('QUERY_SECRET')->doesntExpectOutputToContain('secret-key')->assertSuccessful();
    }
}
