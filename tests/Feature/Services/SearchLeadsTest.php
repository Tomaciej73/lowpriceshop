<?php

namespace Tests\Feature\Services;

use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchForm;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Models\User;
use App\Notifications\StockAlertNotification;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\NotificationsHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\SearchLeadExtractor;
use App\Services\SearchOfferVerifier;
use App\Services\SearchPreferences;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;
use Tests\Traits\CurrencyConversionTrait;

class SearchLeadsTest extends TestCase
{
    use CurrencyConversionTrait;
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

    private function offer(?string $stock = 'InStock', ?float $price = 379, string $currency = 'PLN'): string
    {
        return '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => self::TITLE,
            'offers' => ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => $currency,
                'availability' => $stock === null ? null : 'https://schema.org/'.$stock]]).'</script>';
    }

    public function test_opening_found_stores_only_reads_results_and_search_starts_on_submit(): void
    {
        $queue = Queue::fake();
        $product = Product::factory()->create(['title' => 'My tracked humidifier', 'user_id' => auth()->id()]);

        $this->get(ProductResource::getUrl('view', ['record' => $product]))->assertOk()
            ->assertSeeInOrder(['Price history', 'Found stores'])
            ->assertSee('aria-controls="pb-tab-search"', false);

        Livewire::test(ViewProduct::class, ['record' => $product->id])->set('productTab', 'search');
        $tab = Livewire::test(CreateViaSearchForm::class, ['product' => $product]);
        $tab->assertSet('searchQuery', $product->title)->assertSee('No saved searches yet');
        $queue->assertNothingPushed();
        Http::assertNothingSent();

        $tab->fillForm(['keyword' => self::TITLE])->call('save')->assertHasNoErrors()
            ->assertNoRedirect()->assertSet('searchQuery', self::TITLE);

        $queue->assertPushed(CacheSearchResults::class, fn (CacheSearchResults $job): bool => $job->productId === $product->id && $job->searchQuery === self::TITLE);
    }

    public function test_previous_product_searches_keep_offers_and_leads_after_cache_expiry(): void
    {
        $queue = Queue::fake();
        $product = Product::factory()->create(['title' => self::TITLE, 'user_id' => auth()->id()]);
        $available = 'https://ready.example.test/p/smartmi';
        $unavailable = 'https://sold.example.test/p/smartmi';
        $older = $product->offerSearches()->create([
            'user_id' => auth()->id(), 'query' => 'Earlier search',
            'offers' => [['url' => 'https://early.example.test/item', 'title' => 'Earlier store']], 'leads' => [],
        ]);
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $available, 'title' => self::TITLE], ['url' => $unavailable, 'title' => self::TITLE],
            ]]),
            $available => Http::response($this->offer()),
            $unavailable => Http::response($this->offer('OutOfStock', 359.99)),
        ]);

        (new CacheSearchResults(self::TITLE, productId: $product->id))->handle();

        $latest = $product->offerSearches()->latest('id')->firstOrFail();
        $this->assertSame([$available], array_column($latest->offers, 'url'));
        $this->assertSame([$unavailable], array_column($latest->leads, 'url'));
        $this->assertArrayNotHasKey('html', $latest->offers[0]);
        Cache::flush();
        UrlResearch::query()->delete();

        $tab = Livewire::test(CreateViaSearchForm::class, ['product' => $product]);
        $tab->assertSee($available, false)->assertSee($unavailable, false)->assertSee('Previous searches')
            ->set('savedSearchId', (string) $older->id)->assertSee('Earlier store')->assertDontSee($unavailable, false);

        config(['services.searxng.enabled' => false]);
        Livewire::test(CreateViaSearchForm::class, ['product' => $product])
            ->assertSee($available, false)->assertDontSee('Start a search');
        $queue->assertNotPushed(CacheSearchResults::class);

        $this->actingAs(User::factory()->create());
        Livewire::test(CreateViaSearchForm::class, ['product' => $product])->assertForbidden();
    }

    public function test_search_shows_the_store_currency_first_for_verified_offers_and_leads(): void
    {
        auth()->user()->forceFill(['primary_currency' => null, 'secondary_currency' => null])->save();
        $this->enableCurrencyConversion(currency: 'PLN');
        SettingsHelper::setSetting('default_locale_settings', ['locale' => 'pl_PL', 'currency' => 'PLN']);
        $this->addExchangeRate(now()->toDateString(), 4.03252, quote: 'PLN');

        $available = 'https://shop.example.test/p/available';
        $unavailable = 'https://shop.example.test/p/unavailable';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $available, 'title' => self::TITLE],
                ['url' => $unavailable, 'title' => self::TITLE],
            ]]),
            $available => Http::response($this->offer('InStock', 123, 'USD')),
            $unavailable => Http::response($this->offer('OutOfStock', 100, 'USD')),
        ]);
        SearchService::new()->build(self::TITLE);

        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE]);
        $price = CurrencyHelper::toString(123, iso: 'USD');
        $leadPrice = CurrencyHelper::toString(100, iso: 'USD');
        $widget
            ->assertSee($price.' ('.CurrencyHelper::toString(496, iso: 'PLN').')')
            ->assertSee($leadPrice.' ('.CurrencyHelper::toString(403.25, iso: 'PLN').')');
    }

    public function test_search_shows_the_viewers_account_currencies(): void
    {
        $this->enableCurrencyConversion(currency: 'PLN', enabled: false);
        $this->addExchangeRate(now()->toDateString(), 5, 'EUR', 'PLN');
        $this->addExchangeRate(now()->toDateString(), 4, 'USD', 'PLN');
        $available = 'https://shop.example.test/p/available';
        $unavailable = 'https://shop.example.test/p/unavailable';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => $available, 'title' => self::TITLE],
                ['url' => $unavailable, 'title' => self::TITLE],
            ]]),
            $available => Http::response($this->offer('InStock', 125, 'USD')),
            $unavailable => Http::response($this->offer('OutOfStock', 100, 'USD')),
        ]);
        SearchService::new()->build(self::TITLE);

        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])
            ->assertSee('€100.00 ($125.00)')
            ->assertSee('€80.00 ($100.00)')
            ->filterTable('max', ['max_price' => 110])
            ->assertCanSeeTableRecords([UrlResearch::where('url', $available)->sole()])
            ->filterTable('max', ['max_price' => 95])
            ->assertCanNotSeeTableRecords([UrlResearch::where('url', $available)->sole()]);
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

    public function test_watching_an_unavailable_offer_displays_the_quote_and_mails_once_when_it_returns(): void
    {
        Notification::fake();
        $owner = auth()->user();
        $owner->forceFill(['settings' => ['notifications' => ['mail' => ['enabled' => true]]]])->save();
        NotificationsHelper::setSetting('mail', 'enabled', true);
        $offerUrl = 'https://eltrox.example.test/p/smartmi-3-lite';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [['url' => $offerUrl, 'title' => self::TITLE]]]),
            'eltrox.example.test/*' => Http::sequence()
                ->push($this->offer('OutOfStock', 330.89))
                ->push($this->offer('OutOfStock', null))
                ->push($this->offer(null, 330.89))
                ->push($this->offer('InStock', 340.00))
                ->whenEmpty(Http::response($this->offer('InStock', 340.00))),
        ]);

        SearchService::new()->build(self::TITLE);
        app()->setLocale('pl');
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE])
            ->assertSee('Obserwuj i powiadom o dostępności')
            ->call('trackLead', hash('sha256', $offerUrl))->assertRedirect();

        $product = Product::sole();
        $listing = $product->urls()->sole();
        $this->assertTrue($listing->notify_when_available);
        $this->assertFalse($product->notify_in_stock);
        $this->assertSame(StockStatus::OutOfStock, $listing->getAvailabilityStatus());
        $this->assertSame(330.89, $listing->pending_offer_quote['price']);
        $this->assertSame(0, $listing->prices()->count());
        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSee('Gdzie kupić')->assertSee('eltrox.example.test')
            ->assertSee(CurrencyHelper::toString(330.89, iso: 'PLN'))
            ->assertSee('Niedostępny')->assertSee('Powiadomimy Cię, gdy ta oferta znów będzie dostępna.')
            ->assertDontSee('Oczekuje na pierwszą cenę');

        $this->assertTrue($listing->updatePrice());
        $this->assertSame(330.89, $listing->fresh()->pending_offer_quote['price']);
        $this->assertNull($listing->updatePrice());
        $this->assertSame(StockStatus::OutOfStock, $listing->fresh()->getAvailabilityStatus());
        Notification::assertNothingSent();

        $this->assertEquals(340, $listing->updatePrice()->price);
        $this->assertNull($listing->fresh()->pending_offer_quote);
        $this->assertNull($listing->fresh()->getAvailabilityStatus());
        $listing->fresh()->updatePrice();
        Notification::assertSentTo($owner, StockAlertNotification::class, 1);
        Notification::assertSentTo($owner, StockAlertNotification::class, fn ($notification, $channels): bool => in_array('mail', $channels, true));
    }

    public function test_an_existing_pending_offer_uses_its_owners_research_and_can_enable_an_alert(): void
    {
        Notification::fake();
        $owner = auth()->user();
        $product = Product::factory()->create(['title' => self::TITLE, 'user_id' => $owner->id]);
        $offerUrl = 'https://eltrox.example.test/p/smartmi-3-lite';
        $listing = Url::trackPendingOffer($offerUrl, $owner->id, $product->id);
        $observation = [
            'url' => $offerUrl, 'title' => self::TITLE, 'price_currency' => 'PLN', 'availability' => 'out_of_stock',
            'verification_reason' => 'unavailable', 'verification_version' => SearchOfferVerifier::VERSION, 'verified_at' => now(),
        ];
        UrlResearch::create($observation + ['user_id' => $owner->id, 'price' => 330.89]);
        UrlResearch::create($observation + ['user_id' => User::factory()->create()->id, 'price' => 12.34]);

        $this->assertNull($listing->pending_offer_quote);
        app()->setLocale('pl');
        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSee(CurrencyHelper::toString(330.89, iso: 'PLN'))->assertDontSee(CurrencyHelper::toString(12.34, iso: 'PLN'))
            ->assertSee('Niedostępny')->assertSee('Powiadom o dostępności')
            ->callAction('stockAlert', arguments: ['url' => $listing->id, 'enabled' => true]);

        $listing->refresh();
        $this->assertTrue($listing->notify_when_available);
        $this->assertSame(StockStatus::OutOfStock, $listing->getAvailabilityStatus());
        $this->assertSame(330.89, $listing->pending_offer_quote['price']);
        Notification::assertNothingSent();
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

    public function test_a_blocked_offer_with_a_trailing_variant_code_can_start_a_search_by_its_name(): void
    {
        $url = 'https://sport.example.test/p/buty-do-biegania-meskie-kiprun-kipcore/353286/c381c183m8873071';
        $name = 'buty do biegania meskie kiprun kipcore';
        Http::fake([
            'sport.example.test/*' => Http::response('Blocked', 403),
            'searx.example.test/*' => Http::response(['results' => []]),
        ]);

        $service = SearchService::new()->build($url);

        $this->assertSame($name, $service->getLookupQuery());
        $this->assertSame('access_denied', $service->getCachedLeads()[0]['reason']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'searx.example.test') && $request['q'] === $name);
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
