<?php

namespace Tests\Feature\Services;

use App\Filament\Pages\AppSettingsPage;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchForm;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Jobs\CacheSearchResults;
use App\Models\Price;
use App\Models\Product;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\SearchFallbackService;
use App\Services\SearchService;
use App\Services\TavilySearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
            'services.search_fallback.order' => 'brave,tavily',
            'services.brave.api_key' => null,
            'services.brave.base_url' => 'https://brave.example.test',
            'services.brave.monthly_limit' => 1000,
            'services.tavily.api_key' => null,
            'services.tavily.base_url' => 'https://tavily.example.test',
            'services.exa.api_key' => null,
            'services.exa.base_url' => 'https://exa.example.test',
            'services.serper.api_key' => null,
            'services.serper.starter_limit' => 0,
            'services.serper.shopping_url' => 'https://serper.example.test/shopping',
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
        config(['services.searxng.enabled' => true, 'services.brave.api_key' => 'test-key', 'services.tavily.api_key' => 'test-key']);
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
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'searx.example.test')
            && $request['q'] === self::EAN && str_contains($request['disabled_engines'], 'braveapi__general'));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'brave.example.test')
            || str_contains($request->url(), 'tavily.example.test'));
    }

    public function test_backup_search_runs_only_after_normal_results_fail_verification(): void
    {
        config(['services.searxng.enabled' => true, 'services.brave.api_key' => 'test-key', 'services.tavily.api_key' => 'test-key']);
        $blocked = 'https://blocked.example.test/p/unreadable';
        $available = 'https://backup.example.test/p/available';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [['title' => self::TITLE, 'url' => $blocked]]]),
            'blocked.example.test/*' => Http::response('Access denied', 403),
            'brave.example.test/*' => Http::response(['web' => ['results' => [
                ['title' => self::TITLE, 'url' => $blocked, 'description' => 'Cena: 319,99 zł'],
            ]]]),
            'tavily.example.test/usage' => Http::response($this->usage()),
            'tavily.example.test/search' => Http::response(['results' => [
                ['title' => self::TITLE, 'url' => $blocked],
                ['title' => self::TITLE, 'url' => $available],
            ]]),
            'backup.example.test/*' => Http::response($this->offer()),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$available], $search->getResults()->pluck('url')->all());
        $lead = collect($search->getCachedLeads())->firstWhere('url', $blocked);
        $this->assertSame(319.99, $lead['discovery_quote']['price']);
        $this->assertSame('Brave', $lead['discovery_quote']['source']);
        $this->assertNull(UrlResearch::where('url', $blocked)->sole()->price);
        $requests = Http::recorded()->pluck('0');
        $visited = $requests->map(fn (Request $request): string => $request->url())->all();
        $brave = $requests->search(fn (Request $request): bool => str_contains($request->url(), 'brave.example.test'));
        $this->assertIsInt($brave);
        $this->assertLessThan(array_search('https://tavily.example.test/usage', $visited, true), $brave);
        $this->assertContains($blocked, array_slice($visited, 0, $brave));
        $this->assertSame(1, count(array_keys($visited, $blocked, true)));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search'
            && $request['search_depth'] === 'basic' && $request['auto_parameters'] === false && ! isset($request['country']));
    }

    public function test_serper_candidates_are_verified_and_its_starter_budget_does_not_renew(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 23:59:00', 'UTC'));
        auth()->user()->forceFill(['search_preferences' => ['countries' => ['PL'], 'language' => 'pl-PL']])->save();
        config(['services.serper.api_key' => 'test-serper-key']);
        $fallback = app(SearchFallbackService::class);
        $available = 'https://shop.example.test/p/available';
        $blocked = 'https://blocked.example.test/p/unreadable';
        Http::fake([
            'serper.example.test/shopping' => Http::response(['shopping' => [
                ['title' => self::TITLE, 'link' => $available, 'price' => '1,00 zł'],
                ['title' => self::TITLE, 'link' => $blocked, 'price' => '319,99 zł'],
            ]]),
            'shop.example.test/*' => Http::response($this->offer()),
            'blocked.example.test/*' => Http::response('Access denied', 403),
        ]);
        $this->assertSame('disabled', $fallback->search('serper', self::TITLE)['status']);
        Http::assertNothingSent();

        config(['services.serper.starter_limit' => 1]);
        $search = SearchService::new()->build(self::TITLE);
        $this->assertSame([$available], $search->getResults()->pluck('url')->all());
        $this->assertSame(319.99, collect($search->getCachedLeads())->firstWhere('url', $blocked)['discovery_quote']['price']);
        $this->assertNull(UrlResearch::where('url', $blocked)->sole()->price);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://serper.example.test/shopping'
            && $request->method() === 'POST' && $request->hasHeader('X-API-KEY', 'test-serper-key')
            && $request['q'] === self::TITLE && $request['gl'] === 'pl' && $request['hl'] === 'pl');

        $this->travel(2)->minutes();
        Cache::flush();
        $this->assertSame('quota_exhausted', $fallback->search('serper', self::TITLE)['status']);
        $this->assertSame([
            'status' => 'quota_exhausted', 'limit' => 1, 'remaining' => 0, 'renewal_at' => null, 'retry_at' => null,
        ], $fallback->statuses()['serper']);
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => $request->url() === 'https://serper.example.test/shopping'));
    }

    public function test_serper_stops_when_its_provider_reports_exhaustion(): void
    {
        config(['services.serper.api_key' => 'test-serper-key', 'services.serper.starter_limit' => 10]);
        Http::fake(['serper.example.test/shopping' => Http::response([], 402)]);
        $fallback = app(SearchFallbackService::class);

        $this->assertSame('quota_exhausted', $fallback->search('serper', self::TITLE)['status']);
        $this->travel(1)->month();
        $this->assertSame('quota_exhausted', $fallback->search('serper', self::TITLE)['status']);
        $this->assertNull($fallback->statuses()['serper']['retry_at']);
        Http::assertSentCount(1);
    }

    public function test_a_single_verified_store_does_not_skip_backup_when_an_offer_cannot_be_read(): void
    {
        config(['services.searxng.enabled' => true, 'services.brave.api_key' => 'test-key']);
        $blocked = 'https://blocked.example.test/oferta/air-washer';
        $available = 'https://store.example.test/p/available';
        $alternative = 'https://backup.example.test/p/available';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $blocked, 'title' => self::TITLE, 'content' => 'Cena: 289,99 PLN'],
                ['url' => $available, 'title' => self::TITLE],
            ]]),
            'blocked.example.test/*' => Http::response('Access denied', 403),
            'store.example.test/*' => Http::response($this->offer()),
            'backup.example.test/*' => Http::response($this->offer()),
            'brave.example.test/*' => Http::response(['web' => ['results' => [
                ['url' => $alternative, 'title' => self::TITLE],
            ]]]),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$available, $alternative], $search->getResults()->pluck('url')->all());
        $lead = collect($search->getCachedLeads())->firstWhere('url', $blocked);
        $this->assertSame('SearXNG', $lead['discovery_quote']['source']);
        $this->assertSame(289.99, $lead['discovery_quote']['price']);
        $this->assertFalse(UrlResearch::where('url', $blocked)->sole()->verified_offer);
        $this->assertSame(0, Price::count());
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])
            ->assertSee(__('Indicative price from :source', ['source' => 'SearXNG']));
    }

    public function test_search_excerpts_do_not_attach_prices_to_catalogues_or_to_an_unconfirmed_variant(): void
    {
        config(['services.searxng.enabled' => true]);
        $catalogue = 'https://blocked.example.test/listing?string=air-washer';
        $offer = 'https://blocked.example.test/oferta/air-washer';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $catalogue, 'title' => self::TITLE, 'content' => 'Cena: 289,99 PLN'],
                ['url' => $offer, 'title' => 'Example Air Washer', 'content' => self::TITLE.'. Cena: 299 PLN'],
            ]]),
            'blocked.example.test/*' => Http::response('Access denied', 403),
        ]);

        $search = SearchService::new()->build(self::TITLE);
        $leads = collect($search->getCachedLeads())->keyBy('url');

        $this->assertTrue($search->getResults()->isEmpty());
        $this->assertSame('reference', $leads[$catalogue]['kind']);
        $this->assertArrayNotHasKey('discovery_quote', $leads[$catalogue]);
        $this->assertSame('offer', $leads[$offer]['kind']);
        $this->assertArrayNotHasKey('discovery_quote', $leads[$offer]);
    }

    public function test_a_direct_url_without_product_data_can_show_an_indexed_price_as_a_lead(): void
    {
        config(['services.searxng.enabled' => true]);
        $url = 'https://market.example.test/d/oferta/air-washer-CID99-IDabc.html';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $url, 'title' => self::TITLE, 'content' => 'Cena: 269 PLN'],
            ]]),
            'market.example.test/*' => Http::response('<html><title>Marketplace</title><div id="app"></div></html>'),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertTrue($search->getResults()->isEmpty());
        $lead = collect($search->getCachedLeads())->sole();
        $this->assertSame('offer', $lead['kind']);
        $this->assertSame('unconfirmed_product', $lead['reason']);
        $this->assertSame(269.0, $lead['discovery_quote']['price']);
        $this->assertNull(UrlResearch::sole()->price);
    }

    public function test_brave_returns_a_verified_offer_without_spending_tavily_credits(): void
    {
        config(['services.brave.api_key' => 'test-brave-key', 'services.tavily.api_key' => 'test-tavily-key']);
        $url = 'https://brave-offer.example.test/p/available';
        Http::fake([
            'brave.example.test/*' => Http::response(['web' => ['results' => [['url' => $url, 'title' => self::TITLE]]]]),
            'brave-offer.example.test/*' => Http::response($this->offer()),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$url], $search->getResults()->pluck('url')->all());
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://brave.example.test/res/v1/web/search?')
            && $request->hasHeader('X-Subscription-Token', 'test-brave-key') && $request['country'] === 'ALL');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'tavily.example.test'));
    }

    public function test_backup_uses_the_accounts_priority_market_and_language_before_going_global(): void
    {
        $owner = auth()->user();
        $owner->forceFill(['search_preferences' => ['countries' => ['ALL'], 'primary_country' => 'PL', 'language' => 'pl-PL']])->save();
        config(['services.brave.api_key' => 'test-key', 'services.tavily.api_key' => 'test-key']);
        $local = 'https://local.example.test/p/available';
        $world = 'https://world.example.test/p/available';
        $singapore = 'https://singapore.example.test/p/available';
        Http::fake([
            'brave.example.test/*' => Http::sequence()
                ->push(['web' => ['results' => [['url' => $local, 'title' => self::TITLE]]]])
                ->push(['web' => ['results' => [['url' => $world, 'title' => self::TITLE]]]]),
            'local.example.test/*' => Http::response($this->offer()),
            'world.example.test/*' => Http::response($this->offer()),
            'tavily.example.test/usage' => Http::response($this->usage()),
            'tavily.example.test/search' => Http::response(['results' => [['url' => $singapore, 'title' => self::TITLE]]]),
            'singapore.example.test/*' => Http::response($this->offer(currency: 'SGD')),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$local, $world], $search->getResults()->pluck('url')->all());

        $other = User::factory()->create();
        $other->forceFill(['search_preferences' => ['countries' => ['SG'], 'language' => 'en-SG']])->save();
        $this->actingAs($other);
        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$singapore], $search->getCachedResultUrls());
        $braveRequests = Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), 'https://brave.example.test/'))->pluck('0');
        $this->assertSame(['PL', 'ALL'], $braveRequests->map(fn (Request $request): string => $request['country'])->all());
        $this->assertSame(['pl', 'pl'], $braveRequests->map(fn (Request $request): string => $request['search_lang'])->all());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search'
            && $request['country'] === 'singapore' && $request['language'] === 'en' && $request['filter_by_language'] === true);
    }

    public function test_finding_more_stores_uses_backups_and_keeps_the_products_results_in_its_own_search(): void
    {
        config(['services.searxng.enabled' => true, 'services.brave.api_key' => 'test-key', 'services.tavily.api_key' => 'test-key']);
        $owner = auth()->user();
        $product = Product::factory()->create(['title' => self::TITLE, 'user_id' => $owner->id]);
        $known = 'https://known.example.test/p/available';
        $extra = 'https://extra.example.test/p/available';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [['url' => $known, 'title' => self::TITLE]]]),
            'known.example.test/*' => Http::response($this->offer()),
            'brave.example.test/*' => Http::response(['web' => ['results' => [['url' => $known, 'title' => self::TITLE]]]]),
            'tavily.example.test/usage' => Http::response($this->usage()),
            'tavily.example.test/search' => Http::response(['results' => [['url' => $extra, 'title' => self::TITLE]]]),
            'extra.example.test/*' => Http::response($this->offer()),
        ]);

        $ordinary = SearchService::new()->build(self::TITLE);
        $this->assertSame([$known], $ordinary->getCachedResultUrls());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'brave.example.test'));

        $queue = Queue::fake();
        $form = Livewire::test(CreateViaSearchForm::class, ['product' => $product]);
        $queue->assertNothingPushed();
        $form->call('save')->assertHasNoErrors();
        $job = $queue->pushed(CacheSearchResults::class)->sole();
        $this->assertSame($product->id, $job->productId);
        $this->assertNotSame((new CacheSearchResults(self::TITLE))->uniqueId(), $job->uniqueId());

        auth()->logout();
        $job->handle();
        $this->actingAs($owner);
        $form->call('refreshProgress')->assertSee($extra);

        $this->assertSame([$known], $ordinary->getCachedResultUrls());
        $this->assertSame([$known, $extra], SearchService::new(self::TITLE)->forAdditionalStores($product)->getCachedResultUrls());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search');
    }

    public function test_price_from_the_store_is_visible_while_availability_is_unconfirmed(): void
    {
        config(['services.searxng.enabled' => true]);
        $url = 'https://shop.example.test/p/unknown-stock';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [['url' => $url, 'title' => self::TITLE]]]),
            'shop.example.test/*' => Http::response($this->offer(stock: null)),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([], $search->getCachedResultUrls());
        $lead = collect($search->getCachedLeads())->sole();
        $this->assertSame('unknown_availability', $lead['reason']);
        $this->assertSame(379.0, $lead['price']);
        $this->assertSame('PLN', $lead['currency']);
        app()->setLocale('pl');
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])
            ->assertSee('Dostępność niepotwierdzona')->assertSee('Cena podana przez sklep')
            ->call('trackLead', hash('sha256', $url))->assertRedirect();

        $this->assertDatabaseHas('urls', ['url' => $url, 'store_id' => null]);
        $this->assertSame(0, Price::count());
    }

    public function test_brave_exhaustion_switches_to_tavily_and_both_off_stays_visible_to_admin(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 12));
        config(['services.brave.api_key' => 'test-brave-key', 'services.tavily.api_key' => 'test-tavily-key']);
        $url = 'https://tavily-offer.example.test/p/available';
        Http::fake([
            'brave.example.test/*' => Http::sequence()->push(['error' => ['code' => 'CREDIT_EXHAUSTED']], 402),
            'tavily.example.test/usage' => Http::sequence()->push($this->usage(['plan_usage' => 999])),
            'tavily.example.test/search' => Http::sequence()->push(['results' => [['url' => $url, 'title' => self::TITLE]]]),
            'tavily-offer.example.test/*' => Http::response($this->offer()),
        ]);

        $search = SearchService::new()->build(self::TITLE);
        $this->assertSame([$url], $search->getResults()->pluck('url')->all());
        $this->assertSame(['quota_exhausted', 'ok'], array_column($search->providerDiagnostics, 'status'));

        Cache::flush();
        $search = SearchService::new()->build(self::TITLE);
        $this->assertSame(['quota_exhausted', 'quota_exhausted'], array_column($search->providerDiagnostics, 'status'));
        Http::assertSentCount(4);

        $this->actingAs(User::factory()->admin()->create())->withSession(['ui_locale' => 'pl'])
            ->get(AppSettingsPage::getUrl())
            ->assertOk()
            ->assertSeeText('Żadne zapasowe źródło wyszukiwania nie jest obecnie dostępne')
            ->assertSeeText('Wykorzystano bezpłatną pulę')
            ->assertSeeText('2027-01-01')
            ->assertDontSee('test-brave-key')
            ->assertDontSee('test-tavily-key');
        Http::assertSentCount(4);
    }

    public function test_tavily_first_switches_to_brave_when_the_key_quota_is_exhausted(): void
    {
        config([
            'services.search_fallback.order' => 'tavily,brave',
            'services.brave.api_key' => 'test-brave-key',
            'services.tavily.api_key' => 'test-tavily-key',
        ]);
        Http::fake([
            'tavily.example.test/usage' => Http::response($this->usage() + ['key' => ['limit' => 20, 'usage' => 20]]),
            'brave.example.test/*' => Http::response(['web' => ['results' => []]]),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame(['tavily', 'brave'], array_column($search->providerDiagnostics, 'provider'));
        $this->assertSame(['quota_exhausted', 'ok'], array_column($search->providerDiagnostics, 'status'));
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://tavily.example.test/search');
    }

    public function test_exa_verifies_links_after_brave_and_tavily_cannot_supply_an_offer(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 16:00:00', 'UTC'));
        auth()->user()->forceFill(['search_preferences' => ['countries' => ['PL'], 'language' => 'pl-PL']])->save();
        config([
            'services.brave.api_key' => 'test-brave-key',
            'services.tavily.api_key' => 'test-tavily-key',
            'services.exa.api_key' => 'test-exa-key',
            'services.exa.monthly_limit' => 10,
            'services.exa.max_results' => 100,
        ]);
        $available = 'https://retailer.example.test/p/available';
        $unavailable = 'https://retailer.example.test/p/unavailable';
        Http::fake([
            'brave.example.test/*' => Http::response([], 402),
            'tavily.example.test/usage' => Http::response($this->usage(['plan_usage' => 1000])),
            'exa.example.test/search' => Http::response(['results' => [
                ['title' => self::TITLE, 'url' => $available],
                ['title' => self::TITLE, 'url' => $unavailable],
                ['title' => 'missing URL'],
            ]]),
            $available => Http::response($this->offer()),
            $unavailable => Http::response($this->offer(stock: 'OutOfStock')),
        ]);

        $search = SearchService::new()->build(self::TITLE);

        $this->assertSame([$available], $search->getResults()->pluck('url')->all());
        $this->assertSame(['brave', 'tavily', 'exa'], array_column($search->providerDiagnostics, 'provider'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://exa.example.test/search'
            && $request->hasHeader('x-api-key', 'test-exa-key') && $request['type'] === 'lite'
            && $request['query'] === self::TITLE && $request['userLocation'] === 'PL'
            && str_contains($request['objective'], 'Polish') && $request['numResults'] === 10
            && $request['contents'] === ['highlights' => ['maxCharacters' => 1000]] && ! isset($request['decisions']) && ! isset($request['userIdentifier']));
        $this->assertSame(9, app(SearchFallbackService::class)->statuses()['exa']['remaining']);
    }

    public function test_exa_shares_its_monthly_limit_between_accounts_and_renews_in_utc(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 23:59:58', 'UTC'));
        config(['services.exa.api_key' => 'test-exa-key', 'services.exa.monthly_limit' => 0]);
        Http::fake(['exa.example.test/search' => Http::response(['results' => []])]);
        $fallback = app(SearchFallbackService::class);

        $this->assertFalse(SearchFallbackService::canSearch());
        $this->assertSame('disabled', $fallback->search('exa', self::TITLE)['status']);
        Http::assertNothingSent();

        config(['services.exa.monthly_limit' => 1]);
        $this->assertTrue(SearchFallbackService::canSearch());
        $this->assertSame('ok', $fallback->search('exa', self::TITLE)['status']);

        $this->actingAs(User::factory()->create());
        Cache::flush();
        $this->assertSame('quota_exhausted', $fallback->search('exa', self::TITLE)['status']);
        $exa = $fallback->statuses()['exa'];
        $this->assertSame(0, $exa['remaining']);
        $this->assertSame($exa['renewal_at'], $exa['retry_at']);
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->assertSame(1, $fallback->statuses()['exa']['remaining']);
        $this->assertSame('ok', $fallback->search('exa', self::TITLE)['status']);
        Http::assertSentCount(2);
    }

    public function test_exa_stops_on_remote_exhaustion_and_handles_rate_limits_after_renewal(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 20:00:00', 'UTC'));
        config(['services.exa.api_key' => 'test-exa-key', 'services.exa.monthly_limit' => 10]);
        Http::fake(['exa.example.test/search' => Http::sequence()
            ->push([], 402)
            ->push([], 429, ['Retry-After' => '30'])
            ->push(['results' => []])]);
        $fallback = app(SearchFallbackService::class);

        $this->assertSame('quota_exhausted', $fallback->search('exa', self::TITLE)['status']);
        $this->assertSame('quota_exhausted', $fallback->search('exa', self::TITLE)['status']);
        $this->assertSame(0, $fallback->statuses()['exa']['remaining']);
        Http::assertSentCount(1);

        $this->travel(4)->hours();
        $this->assertSame('rate_limited', $fallback->search('exa', self::TITLE)['status']);
        $this->assertSame('rate_limited', $fallback->search('exa', self::TITLE)['status']);
        Http::assertSentCount(2);
        $this->travel(30)->seconds();
        $this->assertSame('ok', $fallback->search('exa', self::TITLE)['status']);
        Http::assertSentCount(3);
    }

    public function test_brave_local_limit_survives_cache_flush_and_resets_in_utc(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(23, 59, 0));
        config(['services.brave.api_key' => 'test-key', 'services.brave.monthly_limit' => 0]);
        Http::fake(['brave.example.test/*' => Http::response(['web' => ['results' => []]])]);
        $fallback = app(SearchFallbackService::class);

        $this->assertSame('disabled', $fallback->search('brave', self::TITLE)['status']);
        Http::assertNothingSent();

        config(['services.brave.monthly_limit' => 1]);
        $this->assertSame('ok', $fallback->search('brave', self::TITLE)['status']);
        Cache::flush();
        $this->assertSame('quota_exhausted', $fallback->search('brave', self::TITLE)['status']);
        $this->assertSame('quota_exhausted', $fallback->statuses()['brave']['status']);
        Http::assertSentCount(1);

        $this->travel(1)->minute();
        $this->assertSame('ok', $fallback->search('brave', self::TITLE)['status']);
        Http::assertSentCount(2);
    }

    public function test_brave_per_second_rate_limit_is_temporary_and_monthly_zero_header_can_mean_unlimited(): void
    {
        $this->freezeTime();
        config(['services.brave.api_key' => 'test-key']);
        Http::fake(['brave.example.test/*' => Http::sequence()
            ->push(['error' => ['code' => 'RATE_LIMITED']], 429, ['X-RateLimit-Reset' => '1, 200'])
            ->push(['web' => ['results' => []]], 200, ['X-RateLimit-Limit' => '50, 0', 'X-RateLimit-Remaining' => '0, 0'])]);
        $fallback = app(SearchFallbackService::class);

        $this->assertSame('rate_limited', $fallback->search('brave', self::TITLE)['status']);
        $this->assertSame('rate_limited', $fallback->search('brave', self::TITLE)['status']);
        $this->travel(1)->second();
        $this->assertSame('ok', $fallback->search('brave', self::TITLE)['status']);
        $this->assertSame('ok', $fallback->statuses()['brave']['status']);
        Http::assertSentCount(2);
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

    public function test_tavily_can_recheck_credits_after_its_monthly_reset(): void
    {
        $this->travelTo(now('UTC')->setDate(2027, 1, 1)->setTime(0, 5));
        config(['services.tavily.api_key' => 'test-key']);
        Http::fake([
            'tavily.example.test/usage' => Http::sequence()
                ->push($this->usage(['plan_usage' => 1000]))
                ->push($this->usage(['plan_usage' => 0])),
            'tavily.example.test/search' => Http::response(['results' => []]),
        ]);
        $fallback = app(SearchFallbackService::class);

        $this->assertSame('quota_exhausted', $fallback->search('tavily', self::TITLE)['status']);
        $this->assertSame('quota_exhausted', $fallback->search('tavily', self::TITLE)['status']);
        Http::assertSentCount(1);

        $this->travel(1)->hour();
        $this->assertSame('ok', $fallback->search('tavily', self::TITLE)['status']);
        $this->assertSame(999, (int) $fallback->statuses()['tavily']['remaining']);
        Http::assertSentCount(3);
    }

    public function test_backup_search_renewal_uses_the_calendar_month_without_consuming_requests(): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 16:00:00', 'Europe/Warsaw'));
        config([
            'app.timezone' => 'Europe/Warsaw',
            'services.brave.api_key' => 'test-brave-key',
            'services.brave.monthly_limit' => 200,
            'services.tavily.api_key' => 'test-tavily-key',
            'services.exa.api_key' => 'test-exa-key',
            'services.exa.monthly_limit' => 9000,
            'services.serper.api_key' => 'test-serper-key',
            'services.serper.starter_limit' => 500,
        ]);

        $renewal = Carbon::parse('2027-01-01 00:00:00', 'UTC')->timestamp;
        $statuses = app(SearchFallbackService::class)->statuses();
        $this->assertSame($renewal, $statuses['brave']['renewal_at']);
        $this->assertSame($renewal, $statuses['tavily']['renewal_at']);
        $this->assertSame($renewal, $statuses['exa']['renewal_at']);
        $this->assertSame(200, $statuses['brave']['remaining']);
        $this->assertNull($statuses['tavily']['remaining']);
        $this->assertSame(2500, $statuses['exa']['remaining']);
        $this->assertNull($statuses['serper']['renewal_at']);

        $this->actingAs(User::factory()->admin()->create())->withSession(['ui_locale' => 'pl'])
            ->get(AppSettingsPage::getUrl())
            ->assertOk()
            ->assertSeeText('Pakiet odnowi się za')
            ->assertSeeText('Szacowane odnowienie pakietu za')
            ->assertSeeText('Exa')
            ->assertSeeText('Serper.dev')
            ->assertSeeText('Bezpłatna pula startowa jest jednorazowa.')
            ->assertSeeText('Pozostałe zapytania z puli startowej Cenowca 500 / 500')
            ->assertDontSee('test-serper-key')
            ->assertSeeText('Pozostałe zapytania w Cenowcu 2500 / 2500')
            ->assertSeeText('(2027-01-01 01:00 CET)')
            ->assertSeeHtml('datetime="2027-01-01T01:00:00+01:00"')
            ->assertDontSeeText(':time')
            ->assertDontSee('test-brave-key')
            ->assertDontSee('test-tavily-key')
            ->assertDontSee('test-exa-key');
        Http::assertNothingSent();
    }

    public function test_settings_show_the_renewable_serpapi_account_apart_from_serper(): void
    {
        config(['services.discovery.enabled' => true]);
        Http::fake(['discovery.example.test/api/v1/providers/serpapi' => Http::response([
            'status' => 'ok', 'limit' => 250, 'remaining' => 161, 'renewal_date' => '2027-01-07',
        ])]);
        $this->get(AppSettingsPage::getUrl())->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs(User::factory()->admin()->create())->withSession(['ui_locale' => 'pl'])
            ->get(AppSettingsPage::getUrl())
            ->assertOk()
            ->assertSeeText('Serper.dev')
            ->assertSeeText('SerpApi')
            ->assertSeeText('Darmowy plan jest aktywny w Discovery')
            ->assertSeeText('Pozostałe zapytania SerpApi przy ostatnim sprawdzeniu 161 / 250')
            ->assertSeeText('Pakiet odnowi się 2027-01-07')
            ->assertDontSee('test-discovery-key');
        $this->get(AppSettingsPage::getUrl())->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://discovery.example.test/api/v1/providers/serpapi'
            && $request->hasHeader('X-API-Key', 'test-discovery-key'));
    }

    public function test_unsupported_discovery_version_is_visible_in_serpapi_account_status(): void
    {
        config(['services.discovery.enabled' => true]);
        Http::fake(['discovery.example.test/api/v1/providers/serpapi' => Http::response([], 404)]);

        $this->actingAs(User::factory()->admin()->create())->withSession(['ui_locale' => 'pl'])
            ->get(AppSettingsPage::getUrl())
            ->assertOk()
            ->assertSeeText('Przebuduj Discovery, aby odczytać stan konta SerpApi');
        Http::assertSentCount(1);
    }

    public function test_backup_search_renewal_rolls_over_independently_of_a_temporary_retry(): void
    {
        $now = Carbon::parse('2026-12-31 23:59:58', 'UTC');
        $this->travelTo($now);
        config(['services.brave.api_key' => 'test-key', 'services.brave.monthly_limit' => 200]);
        Http::fake([
            'brave.example.test/*' => Http::response(['error' => ['code' => 'RATE_LIMITED']], 429, ['X-RateLimit-Reset' => '1, 2']),
        ]);

        $fallback = app(SearchFallbackService::class);
        $fallback->search('brave', self::TITLE);
        $brave = $fallback->statuses()['brave'];
        $this->assertSame('rate_limited', $brave['status']);
        $this->assertSame($now->timestamp + 1, $brave['retry_at']);
        $this->assertSame($now->timestamp + 2, $brave['renewal_at']);

        $this->travel(2)->seconds();
        $brave = $fallback->statuses()['brave'];
        $this->assertSame(Carbon::parse('2027-02-01 00:00:00', 'UTC')->timestamp, $brave['renewal_at']);
        $this->assertSame(200, $brave['remaining']);
        $this->assertNull($brave['retry_at']);
        Http::assertSentCount(1);
    }

    public function test_backup_search_renewal_is_hidden_for_disabled_or_ineligible_providers(): void
    {
        config([
            'services.brave.api_key' => 'test-brave-key',
            'services.brave.monthly_limit' => 0,
            'services.tavily.api_key' => 'test-tavily-key',
        ]);
        Http::fake(['tavily.example.test/usage' => Http::response($this->usage(['current_plan' => 'Project']))]);

        $fallback = app(SearchFallbackService::class);
        $this->assertSame('requires_free_plan', $fallback->search('tavily', self::TITLE)['status']);
        $statuses = $fallback->statuses();
        $this->assertSame('disabled', $statuses['brave']['status']);
        $this->assertNull($statuses['brave']['renewal_at']);
        $this->assertNull($statuses['tavily']['renewal_at']);
        Http::assertSentCount(1);
    }

    private function offer(string $title = self::TITLE, ?string $stock = 'InStock', string $currency = 'PLN'): string
    {
        return '<script type="application/ld+json">'.json_encode([
            '@type' => 'Product', 'name' => $title, 'gtin13' => self::EAN,
            'mpn' => self::MPN, 'brand' => ['@type' => 'Brand', 'name' => 'Example'],
            'offers' => ['@type' => 'Offer', 'price' => 379, 'priceCurrency' => $currency,
                'availability' => $stock === null ? null : 'https://schema.org/'.$stock],
        ], JSON_THROW_ON_ERROR).'</script>';
    }

    private function usage(array $account = []): array
    {
        return ['account' => array_replace(['current_plan' => 'Researcher', 'plan_usage' => 1,
            'plan_limit' => 1000, 'paygo_usage' => 0, 'paygo_limit' => 0], $account)];
    }
}
