<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchForm;
use App\Jobs\CacheSearchResults;
use App\Models\ProductSource;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\Helpers\IntegrationHelper;
use App\Services\ProductSourceSearchService;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class SearchPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.searxng' => ['enabled' => false, 'url' => null], 'services.discovery.enabled' => false]);
        $this->app->bind(SearchService::class, fn ($app, $args) => new class($args['query'] ?? null) extends SearchService {
            protected function getHydratedResultData(array $result): array
            {
                return ['price' => 129.99, 'title' => $this->searchQuery, 'image' => null, 'strategies' => [], 'html' => '<html>test product</html>',
                    'verified_offer' => true, 'availability' => 'in_stock', 'price_currency' => 'PLN', 'verified_at' => now(),
                    'verification_version' => \App\Services\SearchOfferVerifier::VERSION];
            }
        });
    }

    public function test_discovery_only_results_are_visible_in_the_table_without_a_second_network_search(): void
    {
        $this->actingAs(User::factory()->create());
        $this->configureDiscovery();
        Http::fake(['discovery.example.test/*' => Http::response(['total_results' => 1, 'countries' => [['results' => [
            ['title' => 'Giorgio Beverly Hills', 'url' => 'https://shop.example.test/p/1'],
        ]]]])]);
        SearchService::new()->build('Giorgio Beverly Hills');
        $this->assertSame(1, UrlResearch::searchQuery('Giorgio Beverly Hills')->count());
        $this->assertSame(1, UrlResearch::searchQuery('Giorgio Beverly Hills')->count());
        Http::assertSentCount(1);
    }

    public function test_captcha_falls_back_to_searxng_and_keeps_a_clear_diagnostic(): void
    {
        $this->actingAs(User::factory()->create());
        $this->configureDiscovery();
        config(['services.searxng' => ['enabled' => true, 'url' => 'https://searx.example.test/search', 'timeout' => 15]]);
        Http::fake([
            'discovery.example.test/*' => Http::response(['total_results' => 0, 'countries' => [], 'status' => 'unavailable', 'providers' => [['provider' => 'playwright', 'status' => 'captcha']]]),
            'searx.example.test/*' => Http::response(['results' => [['title' => 'Giorgio Beverly Hills', 'url' => 'https://shop.example.test/p/1']]]),
        ]);
        $service = SearchService::new()->build('Giorgio Beverly Hills');
        $this->assertSame(1, UrlResearch::searchQuery('Giorgio Beverly Hills')->count());
        $this->assertStringContainsString('CAPTCHA', collect($service->getLog())->pluck('message')->implode(' '));
        Http::assertSentCount(2);
    }

    public function test_queue_uses_the_requesting_users_sources_and_snapshots_do_not_cross_users(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        ProductSource::factory()->user($owner)->create();
        ProductSource::factory()->user($other)->create();
        $sourceSearch = \Mockery::mock(ProductSourceSearchService::class);
        $sourceSearch->shouldReceive('search')->once()->with('Giorgio')->andReturn(collect([
            ['title' => 'Giorgio', 'url' => 'https://shop.example.test/p/1'],
        ]));
        $this->app->bind(ProductSourceSearchService::class, fn () => $sourceSearch);
        $this->actingAs($owner);
        $job = new CacheSearchResults('Giorgio');
        $this->actingAs($other);
        $otherJob = new CacheSearchResults('Giorgio');
        $this->assertNotSame($job->uniqueId(), $otherJob->uniqueId());
        $job->handle();
        $this->assertSame([], SearchService::new('Giorgio')->getCachedResultUrls());
        $this->actingAs($owner);
        $this->assertCount(1, SearchService::new('Giorgio')->getCachedResultUrls());
    }

    public function test_env_settings_enable_searxng_without_database_setup_and_database_overrides_are_preserved(): void
    {
        config(['services.searxng' => ['enabled' => true, 'url' => 'https://searx.example.test/search']]);
        $this->assertTrue((bool) IntegrationHelper::isSearchEnabled());
        IntegrationHelper::setSettings(['searxng' => ['enabled' => false]]);
        \Illuminate\Support\Once::flush();
        $this->assertFalse((bool) IntegrationHelper::isSearchEnabled());
    }

    public function test_manual_search_retries_a_completed_query_without_waiting_for_cache_expiry(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $this->configureDiscovery();
        Http::fake(['discovery.example.test/*' => Http::response(['total_results' => 0, 'countries' => []])]);
        SearchService::new()->build('Giorgio');
        Livewire::test(CreateViaSearchForm::class)->set('searchQuery', 'Giorgio')->set('data.keyword', 'Giorgio')->call('save');
        Queue::assertPushed(CacheSearchResults::class);
    }

    private function configureDiscovery(): void
    {
        config(['services.discovery' => ['enabled' => true, 'base_url' => 'https://discovery.example.test', 'api_key' => 'test-key', 'countries' => 'PL', 'timeout' => 50]]);
    }
}
