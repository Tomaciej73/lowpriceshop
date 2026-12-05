<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Models\Price;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\SearchService;
use App\Services\TavilySearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ExtendedOfferSearchTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Example Air Washer 3 Lite';

    private const string EAN = '6970403203459';

    private const string MPN = 'MODEL519001EU';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Cache::flush();
        Http::preventStrayRequests();
        config([
            'services.discovery.enabled' => false,
            'services.discovery.base_url' => 'https://discovery.example.test',
            'services.discovery.api_key' => 'test-discovery-key',
            'services.searxng.enabled' => false,
            'services.searxng.url' => 'https://searx.example.test/search',
            'services.tavily.api_key' => null,
            'services.tavily.base_url' => 'https://tavily.example.test',
        ]);
    }

    public function test_a_reported_price_survives_a_blocked_page_without_entering_price_history(): void
    {
        $this->freezeTime();
        config(['services.discovery.enabled' => true]);
        $url = 'https://store.example.test/p/air-washer';
        Http::fake([
            'discovery.example.test/*' => Http::response([
                'providers' => [['provider' => 'serper', 'country' => 'GB', 'status' => 'ok']],
                'countries' => [['country_code' => 'GB', 'results' => [
                    ['title' => self::TITLE, 'url' => $url, 'price' => '51.77', 'currency' => 'GBP'],
                ]]],
            ]),
            'store.example.test/*' => Http::response('Access denied', 403),
        ]);

        $search = SearchService::new()->build(self::TITLE);
        $this->assertSame([], $search->getResults()->all());
        $this->assertSame([
            'price' => 51.77, 'currency' => 'GBP', 'source' => 'Serper', 'country' => 'GB',
            'read_at' => now()->toIso8601String(),
        ], $search->getCachedLeads()[0]['discovery_quote']);
        $this->assertNull(UrlResearch::sole()->price);
        $this->assertSame(0, Price::count());
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])
            ->assertSee(__('Indicative price from :source', ['source' => 'Serper']));
    }

    public function test_discovery_uses_identifiers_read_from_a_product_card_across_markets(): void
    {
        config(['services.discovery.enabled' => true]);
        $source = 'https://source.example.test/p/air-washer';
        $foreign = 'https://foreign.example.test/p/luftwaescher';
        Http::fake([
            'source.example.test/*' => Http::response($this->offer()),
            'discovery.example.test/*' => Http::response([
                'countries' => [['country_code' => 'DE', 'results' => [
                    ['title' => 'Luftwäscher 3 Lite', 'url' => $foreign, 'price' => 49.95, 'currency' => 'EUR'],
                ]]],
            ]),
            'foreign.example.test/*' => Http::response($this->offer(title: 'Luftwäscher 3 Lite', currency: 'EUR')),
        ]);
        $search = SearchService::new()->build($source);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'discovery.example.test')
            && $request['countries'] === ['ALL']
            && $request['upc'] === self::EAN && $request['part_number'] === self::MPN
            && $request['query'] === self::TITLE);
        $this->assertSame([$source, $foreign], $search->getResults()->pluck('url')->all());
    }

    public function test_search_by_code_can_show_an_unconfirmed_quote_from_the_index(): void
    {
        config(['services.discovery.enabled' => true]);
        $url = 'https://blocked.example.test/p/air-washer';
        Http::fake([
            'discovery.example.test/*' => Http::response(['countries' => [['country_code' => 'US', 'results' => [
                ['title' => self::TITLE, 'url' => $url, 'price' => 80, 'currency' => 'USD'],
            ]]]]),
            'blocked.example.test/*' => Http::response('Access denied', 403),
        ]);

        foreach (['upc' => self::EAN, 'part_number' => self::MPN] as $field => $code) {
            $search = SearchService::new()->build($code);
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'discovery.example.test') && ($request[$field] ?? null) === $code);
            $this->assertTrue($search->getResults()->isEmpty());
            $lead = $search->getCachedLeads()[0];
            $this->assertSame($url, $lead['url']);
            $this->assertSame('USD', $lead['discovery_quote']['currency']);
            $this->assertTrue($lead['code_unconfirmed']);
        }
    }

    public function test_related_queries_can_confirm_a_product_before_using_the_backup(): void
    {
        config(['services.searxng.enabled' => true, 'services.tavily.api_key' => 'test-key']);
        $soldOut = 'https://sold.example.test/p/sold';
        $available = 'https://store.example.test/p/available';
        Http::fake([
            'searx.example.test/*' => fn (Request $request) => Http::response(['results' => [
                ['title' => self::TITLE, 'url' => $request['q'] === self::EAN ? $available : $soldOut],
            ]]),
            'sold.example.test/*' => Http::response($this->offer(stock: 'OutOfStock')),
            'store.example.test/*' => Http::response($this->offer()),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$available], $search->getResults()->pluck('url')->all());
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'searx.example.test') && $request['q'] === self::EAN);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'tavily.example.test'));
    }

    public function test_backup_search_runs_only_after_normal_results_fail_verification(): void
    {
        config(['services.searxng.enabled' => true, 'services.tavily.api_key' => 'test-key']);
        $blocked = 'https://blocked.example.test/p/unreadable';
        $available = 'https://backup.example.test/p/available';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [['title' => self::TITLE, 'url' => $blocked]]]),
            'blocked.example.test/*' => Http::response('Access denied', 403),
            'tavily.example.test/usage' => Http::response($this->usage()),
            'tavily.example.test/search' => Http::response(['results' => [
                ['title' => self::TITLE, 'url' => $blocked],
                ['title' => self::TITLE, 'url' => $available],
            ]]),
            'backup.example.test/*' => Http::response($this->offer()),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$available], $search->getResults()->pluck('url')->all());
        $requests = Http::recorded()->pluck('0');
        $visited = $requests->map(fn (Request $request): string => $request->url())->all();
        $this->assertContains($blocked, array_slice($visited, 0, array_search('https://tavily.example.test/usage', $visited, true)));
        $this->assertSame(1, count(array_keys($visited, $blocked, true)));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search'
            && $request['search_depth'] === 'basic' && $request['auto_parameters'] === false && ! isset($request['country']));
    }

    public function test_a_paid_or_exhausted_tavily_account_never_sends_a_search(): void
    {
        config(['services.tavily.api_key' => 'test-key']);
        Http::fake(['tavily.example.test/usage' => Http::sequence()
            ->push($this->usage(['current_plan' => 'Bootstrap']))
            ->push($this->usage(['paygo_limit' => 100]))
            ->push($this->usage(['plan_usage' => 1000]))]);

        $fallback = app(TavilySearchService::class);
        $this->assertSame('requires_free_plan', $fallback->search(self::TITLE)['status']);
        $this->assertSame('requires_free_plan', $fallback->search(self::TITLE)['status']);
        $this->assertSame('quota_exhausted', $fallback->search(self::TITLE)['status']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search');
    }

    private function offer(string $title = self::TITLE, string $stock = 'InStock', string $currency = 'PLN'): string
    {
        return '<script type="application/ld+json">'.json_encode([
            '@type' => 'Product', 'name' => $title, 'gtin13' => self::EAN,
            'mpn' => self::MPN, 'brand' => ['@type' => 'Brand', 'name' => 'Example'],
            'offers' => ['@type' => 'Offer', 'price' => 379, 'priceCurrency' => $currency,
                'availability' => 'https://schema.org/'.$stock],
        ], JSON_THROW_ON_ERROR).'</script>';
    }

    private function usage(array $account = []): array
    {
        return ['account' => array_replace(['current_plan' => 'Researcher', 'plan_usage' => 1,
            'plan_limit' => 1000, 'paygo_usage' => 0, 'paygo_limit' => 0], $account)];
    }
}
