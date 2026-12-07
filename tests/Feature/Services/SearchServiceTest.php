<?php

namespace Tests\Feature\Services;

use App\Enums\Icons;
use App\Models\UrlResearch;
use App\Services\Helpers\IntegrationHelper;
use App\Services\SearchService;
use App\Services\Localization\UiMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SearchServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_captcha_is_one_translatable_provider_warning_instead_of_an_empty_success(): void
    {
        config(['services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test',
            'api_key' => 'fixture-key', 'countries' => 'ALL']]);
        Http::fake(['discovery.example.test/*' => Http::response(['countries' => [], 'total_results' => 0,
            'providers' => [['country' => 'PL', 'status' => 'captcha'], ['country' => 'DE', 'status' => 'captcha']]])]);
        $service = new SearchService('Fixture product');
        $service->logReset()->getDiscoveryResults();
        $entries = $service->getLog();
        $this->assertCount(1, $entries);
        $this->assertTrue($service->hasProviderFailure());
        app()->setLocale('pl');
        $this->assertStringContainsString('niedostępne (PL, DE)', UiMessage::render($entries[0]));
        app()->setLocale('en');
        $this->assertStringContainsString('unavailable (PL, DE)', UiMessage::render($entries[0]));
    }

    public function test_stops_hydrating_after_the_configured_number_of_priced_results()
    {
        $service = new class('laptop') extends SearchService
        {
            public function getMaxPricedResults(): int
            {
                return 2;
            }

            protected function getHydratedResultData(array $result): array
            {
                $price = match ($result['url']) {
                    'https://example.com/priced-1' => 100.0,
                    'https://example.com/priced-2' => 200.0,
                    'https://example.com/priced-3' => 300.0,
                    default => null,
                };

                return [
                    'price' => $price,
                    'title' => 'Laptop',
                    'verified_offer' => $price !== null, 'availability' => 'in_stock', 'price_currency' => 'PLN',
                    'verified_at' => now(), 'verification_version' => \App\Services\SearchOfferVerifier::VERSION,
                    'image' => null,
                    'strategies' => [],
                    'is_product_page' => null,
                    'html' => null,
                ];
            }
        };

        $service->results = collect([
            ['title' => 'One', 'url' => 'https://example.com/priced-1', 'domain' => 'example.com'],
            ['title' => 'Two', 'url' => 'https://example.com/no-price', 'domain' => 'example.com'],
            ['title' => 'Three', 'url' => 'https://example.com/priced-2', 'domain' => 'example.com'],
            ['title' => 'Four', 'url' => 'https://example.com/priced-3', 'domain' => 'example.com'],
        ]);

        $savedUrls = [];
        UrlResearch::saved(function (UrlResearch $research) use (&$savedUrls) {
            $savedUrls[] = $research->url;
        });

        $service->hydrateWithScrapedData();

        // Each processed result must be persisted exactly once (guards against double hydration/persistence).
        $this->assertSame([
            'https://example.com/priced-1',
            'https://example.com/no-price',
            'https://example.com/priced-2',
        ], $savedUrls);

        $this->assertSame([
            'https://example.com/priced-1',
            'https://example.com/priced-2',
        ], $service->results->pluck('url')->all());

        $this->assertSame([
            'https://example.com/priced-1',
            'https://example.com/no-price',
            'https://example.com/priced-2',
        ], UrlResearch::query()->orderBy('id')->pluck('url')->all());

        $this->assertSame(2, UrlResearch::query()->whereNotNull('price')->count());
    }

    public function test_logs_unresponsive_engines_when_search_backend_returns_none()
    {
        IntegrationHelper::setSettings([
            'searxng' => [
                'enabled' => true,
                'url' => 'https://searxng.example.com/search',
            ],
        ]);

        Http::fake([
            'searxng.example.com/*' => Http::response([
                'query' => 'gateway max',
                'number_of_results' => 0,
                'results' => [],
                'unresponsive_engines' => [
                    ['brave', 'Suspended: too many requests'],
                    ['duckduckgo', 'CAPTCHA'],
                    ['qwant', 'Access denied (suspended_time=180)'],
                ],
            ]),
        ]);
        $log = Log::spy();

        $service = new SearchService('gateway max');
        $service->getRawResults();
        $this->assertTrue($service->hasProviderFailure());
        $this->assertSame([
            ['provider' => 'searxng', 'status' => 'unavailable', 'results' => 0],
        ], $service->providerDiagnostics);

        $messages = collect($service->getLog())->pluck('message');

        $this->assertContains('Search engine brave: Too many requests', $messages);
        $this->assertContains('Search engine duckduckgo: CAPTCHA required', $messages);
        $this->assertContains('Search engine qwant: Access denied by provider', $messages);
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'SearXNG pominął silnik qwant')
            && $context['reason'] === 'Access denied by provider')->once();
    }

    public function test_returns_partial_search_results_and_caches_only_a_healthy_response(): void
    {
        config(['services.searxng' => ['enabled' => true, 'url' => 'https://searxng.example.test/search']]);
        $first = ['title' => 'Gateway Max', 'url' => 'https://shop.example.test/p/one'];
        $second = ['title' => 'Gateway Max', 'url' => 'https://shop.example.test/p/two'];
        Http::fake([
            'searxng.example.test/*' => Http::sequence()
                ->push(['results' => [], 'unresponsive_engines' => [['google', 'CAPTCHA']]])
                ->push(['results' => [$first], 'unresponsive_engines' => [['google', 'CAPTCHA']]])
                ->push(['results' => [$first, $second], 'unresponsive_engines' => []]),
        ]);

        $unavailable = (new SearchService('gateway max'))->getRawResults();
        $this->assertSame([], $unavailable->getResults()->all());
        $this->assertTrue($unavailable->hasProviderFailure());

        $partial = (new SearchService('gateway max'))->getRawResults();
        $this->assertSame([$first['url']], $partial->getResults()->pluck('url')->all());
        $this->assertSame('partial', $partial->providerDiagnostics[0]['status']);

        $healthy = (new SearchService('gateway max'))->getRawResults();
        $this->assertSame([$first['url'], $second['url']], $healthy->getResults()->pluck('url')->all());
        $this->assertFalse($healthy->hasProviderFailure());

        $cached = (new SearchService('gateway max'))->getRawResults();
        $this->assertSame($healthy->getResults()->all(), $cached->getResults()->all());
        Http::assertSentCount(3);
    }

    public function test_marks_fetch_errors_with_a_warning_icon()
    {
        IntegrationHelper::setSettings([
            'searxng' => [
                'enabled' => true,
                'url' => 'https://searxng.example.com/search',
            ],
        ]);

        Http::fake([
            'searxng.example.com/*' => Http::response('404 page not found', 404),
        ]);

        $service = new SearchService('gateway max');
        $service->getRawResults();

        $errorEntry = collect($service->getLog())
            ->first(fn ($entry) => str_contains($entry['message'], 'Error fetching results via SearchXNG'));

        $this->assertNotNull($errorEntry, 'Expected a fetch error to be logged.');
        $this->assertSame(Icons::Warning->value, data_get($errorEntry, 'data.icon'));
    }

    public function test_completion_headline_warns_when_no_results_are_found()
    {
        IntegrationHelper::setSettings([
            'searxng' => [
                'enabled' => true,
                'url' => 'https://searxng.example.com/search',
            ],
        ]);

        Http::fake([
            'searxng.example.com/*' => Http::response('404 page not found', 404),
        ]);

        $service = new SearchService;
        $service->build('gateway max');

        // The final log entry becomes the collapsed-log headline the user sees.
        $headline = collect($service->getLog())->last();

        $this->assertStringContainsString('No verified available offers', $headline['message']);
        $this->assertSame(Icons::Warning->value, data_get($headline, 'data.icon'));
    }

    public function test_generic_progress_entries_use_the_search_icon_by_default()
    {
        $service = new SearchService('laptop');
        $service->log('Filtering incompatible results');

        $entry = collect($service->getLog())->last();

        $this->assertSame(Icons::Search->value, data_get($entry, 'data.icon'));
    }

    public function test_priced_results_keep_the_success_icon_in_the_log()
    {
        $service = new class('laptop') extends SearchService
        {
            protected function getHydratedResultData(array $result): array
            {
                return [
                    'price' => 100.0,
                    'title' => 'Laptop', 'verified_offer' => true, 'availability' => 'in_stock', 'price_currency' => 'PLN',
                    'verified_at' => now(), 'verification_version' => \App\Services\SearchOfferVerifier::VERSION,
                    'image' => null,
                    'strategies' => [],
                    'is_product_page' => null,
                    'html' => null,
                ];
            }
        };

        $service->results = collect([
            ['title' => 'One', 'url' => 'https://example.com/priced-1', 'domain' => 'example.com'],
        ]);

        $service->hydrateWithScrapedData();

        $priceEntry = collect($service->getLog())
            ->first(fn ($entry) => str_contains($entry['message'], 'Price found'));

        $this->assertNotNull($priceEntry, 'Expected a "Price found" log entry.');
        $this->assertSame(Icons::Success->value, data_get($priceEntry, 'data.icon'));
    }

    public function test_hydration_failures_do_not_serialize_exception_traces_into_the_search_log()
    {
        $service = new class('laptop') extends SearchService
        {
            protected function getHydratedResultData(array $result): array
            {
                throw new Exception('scrape failed', previous: new Exception('root cause'));
            }
        };

        $service->results = collect([
            ['title' => 'Broken', 'url' => 'https://example.com/broken', 'domain' => 'example.com'],
        ]);

        $service->hydrateWithScrapedData();

        $failed = collect($service->getLog())
            ->first(fn ($entry) => str_contains($entry['message'], 'Failed for'));

        $this->assertNotNull($failed);
        $this->assertArrayNotHasKey('trace', $failed['data'] ?? []);
        $this->assertSame(Icons::Warning->value, data_get($failed, 'data.icon'));
        $this->assertSame(1, UrlResearch::query()->count());
    }

    public function test_non_utf8_html_is_sanitized_before_url_research_persist()
    {
        $service = new class('laptop') extends SearchService
        {
            protected function getHydratedResultData(array $result): array
            {
                // Windows-1252 curly quote (0x94) - invalid as UTF-8.
                return [
                    'price' => 12.0,
                    'image' => null,
                    'strategies' => [],
                    'is_product_page' => null,
                    'html' => "<html><body>smart\x94quote</body></html>",
                ];
            }
        };

        $service->results = collect([
            ['title' => 'Legacy', 'url' => 'https://example.com/legacy', 'domain' => 'example.com'],
        ]);

        $service->hydrateWithScrapedData();

        $research = UrlResearch::query()->first();
        $this->assertNotNull($research);
        $this->assertTrue(mb_check_encoding((string) $research->html, 'UTF-8'));
        $this->assertStringNotContainsString("\x94", (string) $research->html);
        $this->assertStringContainsString("\u{201D}", (string) $research->html);
    }

    public function test_add_stores_tolerates_null_domains()
    {
        $service = new SearchService('laptop');
        $service->results = collect([
            ['title' => 'No host', 'url' => 'not-a-url', 'domain' => null],
            ['title' => 'Blank host', 'url' => 'https:///', 'domain' => ''],
        ]);

        $method = new \ReflectionMethod(SearchService::class, 'addStores');
        $method->setAccessible(true);
        $method->invoke($service);

        $this->assertNull($service->results[0]['store_id']);
        $this->assertNull($service->results[1]['store_id']);
    }

    public function test_quiet_mode_skips_search_log_writes()
    {
        $service = SearchService::new('laptop')->setQuiet(true);
        $service->log('should not appear');

        $this->assertSame([], $service->setQuiet(false)->getLog());
    }

    public function test_quiet_mode_does_not_pop_existing_log_entries()
    {
        $service = SearchService::new('laptop');
        $service->log('live progress');

        $before = $service->getLog();
        $this->assertCount(1, $before);

        $service->setQuiet(true)->replaceLastLogEntry('should not replace');

        $this->assertSame($before, $service->setQuiet(false)->getLog());
    }

    public function test_product_source_count_is_interpolated_in_the_log()
    {
        $service = new SearchService('laptop');
        $service->getProductSourceResults();

        $messages = collect($service->getLog())->pluck('message');

        $this->assertTrue($messages->contains('Using 0 product sources'));
        $this->assertFalse(
            $messages->contains(fn ($message) => str_contains($message, ':count')),
            'The :count placeholder should be replaced with the actual count.'
        );
    }
}
