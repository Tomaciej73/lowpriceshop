<?php

namespace Tests\Feature\Services;

use App\Enums\CheckFailureReason;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Models\Product;
use App\Models\User;
use App\Services\SearchLeadExtractor;
use App\Services\SearchPreferences;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SearchLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Smartmi Humidifier 3 Lite';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        config(['services.discovery.enabled' => false, 'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search']);
    }

    private function offer(string $stock = 'InStock'): string
    {
        return '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => self::TITLE,
            'offers' => ['@type' => 'Offer', 'price' => '379', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/'.$stock]]).'</script>';
    }

    public function test_a_forum_link_can_find_a_verified_offer_while_blocked_and_unavailable_pages_remain_leads(): void
    {
        $forum = 'https://forum.example.test/thread';
        $blocked = 'https://allegro.example.test/oferta/smartmi-humidifier-3-lite-19003167061';
        $unavailable = 'https://xkom.example.test/p/old';
        $found = 'https://shop.example.test/p/smartmi-humidifier-3-lite';
        Http::fake(['searx.example.test/*' => Http::response(['results' => array_map(fn ($url) => ['url' => $url, 'title' => self::TITLE, 'content' => 'Dyskusja o produkcie'], [$forum, $blocked, $unavailable])]),
            'forum.example.test/*' => Http::response('<script type="application/ld+json">{"@type":"DiscussionForumPosting"}</script><a href="'.$found.'">'.self::TITLE.'</a>'),
            'allegro.example.test/*' => Http::response('Access denied', 403),
            'xkom.example.test/*' => Http::response($this->offer('OutOfStock')),
            'shop.example.test/*' => Http::response($this->offer())]);
        $service = SearchService::new()->build(self::TITLE);
        $this->assertSame([$found], $service->getResults()->pluck('url')->all());
        $leads = collect($service->getCachedLeads())->keyBy('url');
        $this->assertCount(3, $leads);
        $this->assertSame('access_denied', $leads[$blocked]['reason']);
        $this->assertSame('unavailable', $leads[$unavailable]['reason']);
        $this->assertSame(379.0, $leads[$unavailable]['price']);
        $this->assertSame('PLN', $leads[$unavailable]['currency']);
        $this->assertArrayNotHasKey('price', $leads[$blocked]);
        $this->assertSame(0, Product::count());
        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE]);
        $dom = new Crawler($widget->html());
        $this->assertSame(3, $dom->filter('[data-search-leads] li')->count());
        foreach ($dom->filter('[data-search-leads] a') as $link) {
            $this->assertSame('_blank', $link->getAttribute('target'));
            $this->assertStringContainsString('noopener', $link->getAttribute('rel'));
        }
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test')
            && filter_var($request->header('X-Real-IP')[0] ?? null, FILTER_VALIDATE_IP));
    }

    public function test_a_selected_offer_can_wait_for_a_price_and_later_join_regular_tracking(): void
    {
        $blocked = 'https://store.example.test/p/smartmi-3-lite';
        $reference = 'https://forum.example.test/thread';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $blocked, 'title' => self::TITLE],
                ['url' => $reference, 'title' => self::TITLE],
            ]]),
            'forum.example.test/*' => Http::response('<script type="application/ld+json">{"@type":"DiscussionForumPosting"}</script>'),
            'store.example.test/*' => Http::sequence()->push('Blocked', 403)->push('Blocked', 403)->push($this->offer()),
        ]);
        SearchService::new()->build(self::TITLE);

        $owner = auth()->user();
        $this->actingAs(User::factory()->create());
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])->call('trackLead', hash('sha256', $blocked));
        $this->actingAs($owner);

        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE]);
        $widget->call('trackLead', hash('sha256', $reference));
        $this->assertSame(0, Product::count());
        $sent = Http::recorded()->count();

        $widget->call('trackLead', hash('sha256', $blocked))->assertRedirect();
        Http::assertSentCount($sent);
        $product = Product::sole();
        $url = $product->urls()->sole();
        $this->assertSame($owner->id, $product->user_id);
        $this->assertSame($blocked, $url->url);
        $this->assertNull($url->store_id);
        $this->assertSame(0, $url->prices()->count());
        $this->assertTrue($product->getPriceCache()->isEmpty());

        $this->assertNull($url->updatePrice());
        $this->assertSame(CheckFailureReason::AccessDenied, $url->fresh()->last_check_reason);
        $this->assertSame(0, $url->prices()->count());

        $this->assertEquals(379, $url->updatePrice()->price);
        $this->assertSame('PLN', $url->fresh()->store->currency);
        $this->assertFalse($url->fresh()->last_check_failed);
        $this->assertSame(1, $url->prices()->count());
    }

    public function test_leads_and_personal_exclusions_do_not_leak_between_accounts(): void
    {
        $owner = auth()->user();
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://forum.example.test/thread', 'title' => self::TITLE]]]),
            'forum.example.test/*' => Http::response('<p>Discussion</p>')]);
        SearchService::new()->build(self::TITLE);
        $this->assertCount(1, SearchService::new(self::TITLE)->getCachedLeads());
        $other = User::factory()->create();
        $this->actingAs($other);
        $this->assertSame([], SearchService::new(self::TITLE)->getCachedLeads());
        $this->actingAs($owner);
        $owner->forceFill(['search_preferences' => ['excluded_domains' => ['forum.example.test']]])->save();
        SearchService::new()->build(self::TITLE);
        $this->assertSame([], SearchService::new(self::TITLE)->getCachedLeads());
    }

    public function test_a_blocked_offer_with_a_descriptive_url_can_still_start_a_product_search(): void
    {
        $url = 'https://allegro.example.test/oferta/smartmi-humidifier-3-lite-19003167061';
        Http::fake(['allegro.example.test/*' => Http::response('Blocked', 403),
            'searx.example.test/*' => Http::response(['results' => []])]);
        $service = SearchService::new()->build($url);
        $this->assertSame('smartmi humidifier 3 lite', $service->getLookupQuery());
        $this->assertCount(1, $service->getCachedLeads());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test') && $request['q'] === 'smartmi humidifier 3 lite');
    }

    public function test_link_extraction_is_bounded_and_rejects_private_or_active_content_urls(): void
    {
        config(['search_offers.max_linked_candidates' => 1]);
        $html = '<a href="javascript:alert(1)">'.self::TITLE.'</a>'
            .'<a href="http://127.0.0.1/smartmi-humidifier-3-lite">'.self::TITLE.'</a>'
            .'<a href="https://shop.example.test/p/first">'.self::TITLE.'</a>'
            .'<a href="https://shop.example.test/p/second">'.self::TITLE.'</a>';
        $links = app(SearchLeadExtractor::class)->links($html, 'https://forum.example.test/thread', self::TITLE, new SearchPreferences);
        $this->assertCount(1, $links);
        $this->assertSame('https://shop.example.test/p/first', $links[0]['url']);
        $this->assertSame('https://forum.example.test/thread', $links[0]['source_url']);
    }

    public function test_lead_titles_and_snippets_are_escaped_in_the_interface(): void
    {
        $title = self::TITLE.' <script>window.__qaLeadXss=1</script>';
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://forum.example.test/thread', 'title' => $title, 'content' => '<img src=x onerror=alert(1)>']]]),
            'forum.example.test/*' => Http::response('<p>Discussion</p>')]);
        SearchService::new()->build(self::TITLE);
        $dom = new Crawler(Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])->html());
        $this->assertSame(0, $dom->filter('[data-search-leads] script, [data-search-leads] img')->count());
        $this->assertStringContainsString('<script>', $dom->filter('[data-search-leads]')->text());
    }

    public function test_a_generic_forum_link_uses_the_nearby_product_mention_without_crawling_unrelated_links(): void
    {
        $html = '<p>'.self::TITLE.': <a href="https://shop.example.test/p/12345">Oferta</a></p>'
            .'<p>Inny produkt: <a href="https://shop.example.test/p/98765">Oferta</a></p>';
        $links = app(SearchLeadExtractor::class)->links($html, 'https://forum.example.test/thread', self::TITLE, new SearchPreferences);
        $this->assertSame(['https://shop.example.test/p/12345'], array_column($links, 'url'));
    }

    public function test_cached_offers_remain_visible_with_a_non_utc_application_timezone(): void
    {
        $previousTimezone = date_default_timezone_get();
        try {
            config(['app.timezone' => 'Europe/Warsaw']);
            date_default_timezone_set('Europe/Warsaw');
            Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://shop.example.test/p/available', 'title' => self::TITLE]]]),
                'shop.example.test/*' => Http::response($this->offer())]);
            SearchService::new()->build(self::TITLE);
            $first = \App\Models\UrlResearch::first()->getRawOriginal('verified_at');
            SearchService::new()->build(self::TITLE);
            $this->assertSame($first, \App\Models\UrlResearch::first()->getRawOriginal('verified_at'));
            $this->assertSame(1, \App\Models\UrlResearch::query()->searchQuery(self::TITLE)->count());
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }
}
