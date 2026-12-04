<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\ProductResource\Actions\AddSearchResultUrlBulkAction;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Models\Product;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class SearchOfferPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->actingAs(User::factory()->create());
        Http::preventStrayRequests();
        config(['services.discovery.enabled' => false,
            'services.searxng' => ['enabled' => true, 'url' => 'https://searx.example.test/search', 'timeout' => 15],
            'search_offers.excluded_hosts' => ['ceneo.pl', 'facebook.com'],
            'search_offers.excluded_paths' => ['~/(?:lp|listing)(?:/|$)~i'],
            'search_offers.verification_ttl_seconds' => 300, 'search_offers.minimum_title_overlap' => 0.6]);
    }

    private function html(string $availability = 'InStock', string $title = 'Smartmi Evaporative Humidifier 3 Lite'): string
    {
        return '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => $title,
            'offers' => ['@type' => 'Offer', 'price' => '379', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/'.$availability]]) .'</script>';
    }

    private function fakeSearch(array $urls): void
    {
        Http::fake(['searx.example.test/*' => Http::response(['results' => array_map(fn ($url) => ['url' => $url, 'title' => 'Smartmi Evaporative Humidifier 3 Lite'], $urls)])]);
    }

    public function test_only_matching_available_direct_offers_are_displayed(): void
    {
        $urls = ['https://www.ceneo.pl/176494915', 'https://facebook.com/video/1', 'https://shop.example.test/lp/smartmi',
            'https://shop.example.test/available', 'https://shop.example.test/unavailable', 'https://shop.example.test/wrong-model'];
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => array_map(fn ($url) => ['url' => $url, 'title' => 'Smartmi'], $urls)]),
            'shop.example.test/available' => Http::response($this->html()),
            'shop.example.test/unavailable' => Http::response($this->html('OutOfStock')),
            'shop.example.test/wrong-model' => Http::response($this->html('InStock', 'Smartmi Evaporative Humidifier 3')),
        ]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        $this->assertSame(['https://shop.example.test/available'], UrlResearch::searchQuery('Smartmi Evaporative Humidifier 3 Lite')->pluck('url')->all());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ceneo.pl') || str_contains($request->url(), 'facebook.com') || str_contains($request->url(), '/lp/'));
    }

    public function test_old_price_only_cache_cannot_bypass_verification(): void
    {
        UrlResearch::create(['url' => 'https://shop.example.test/article', 'title' => 'Smartmi', 'price' => 1, 'html' => '<span class="price">1</span>']);
        $this->fakeSearch(['https://shop.example.test/article']);
        Http::fake(['shop.example.test/article' => Http::response('<script type="application/ld+json">{"@type":"Article"}</script>')]);
        SearchService::new()->build('Smartmi');
        $this->assertSame(0, UrlResearch::searchQuery('Smartmi')->count());
        $this->assertFalse(UrlResearch::first()->verified_offer);
    }

    public function test_both_result_links_open_a_new_tab_with_noopener(): void
    {
        $this->fakeSearch(['https://shop.example.test/available']);
        Http::fake(['shop.example.test/available' => Http::response($this->html())]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => 'Smartmi Evaporative Humidifier 3 Lite']);
        $links = (new Crawler($widget->html()))->filter('a[href="https://shop.example.test/available"]');
        $this->assertSame(2, $links->count());
        foreach ($links as $link) {
            $this->assertSame('_blank', $link->getAttribute('target'));
            $this->assertStringContainsString('noopener', $link->getAttribute('rel'));
        }
    }

    public function test_offer_that_sold_out_after_search_cannot_be_added(): void
    {
        $this->fakeSearch(['https://shop.example.test/available']);
        Http::fake(['shop.example.test/available' => Http::sequence()->push($this->html())->push($this->html('OutOfStock'))]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        $result = UrlResearch::first();
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => 'Smartmi Evaporative Humidifier 3 Lite'])
            ->callTableBulkAction(AddSearchResultUrlBulkAction::class, collect([$result]));
        $this->assertSame(0, Product::count());
        $this->assertFalse($result->fresh()->verified_offer);
    }

    public function test_expired_verification_is_not_displayed_as_current_stock(): void
    {
        $this->fakeSearch(['https://shop.example.test/available']);
        Http::fake(['shop.example.test/available' => Http::response($this->html())]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        UrlResearch::query()->update(['verified_at' => now()->subMinutes(6)]);
        $this->assertSame(0, UrlResearch::searchQuery('Smartmi Evaporative Humidifier 3 Lite')->count());
    }

    public function test_a_shared_url_changed_to_another_variant_cannot_reappear_in_an_old_query(): void
    {
        $this->fakeSearch(['https://shop.example.test/available']);
        Http::fake(['shop.example.test/available' => Http::response($this->html())]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        UrlResearch::query()->update(['title' => 'Smartmi Evaporative Humidifier 3']);
        $this->assertSame(0, UrlResearch::searchQuery('Smartmi Evaporative Humidifier 3 Lite')->count());
    }

    public function test_adding_a_verified_foreign_offer_creates_a_tracker_in_its_actual_currency(): void
    {
        $this->fakeSearch(['https://shop.example.test/available']);
        Http::fake(['shop.example.test/available' => Http::response(str_replace('PLN', 'GBP', $this->html()))]);
        SearchService::new()->build('Smartmi Evaporative Humidifier 3 Lite');
        $result = UrlResearch::first();
        $this->assertSame(0, Product::count());
        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => 'Smartmi Evaporative Humidifier 3 Lite']);
        $this->assertSame(0, Product::count());
        // A no-modal action executes on mount. callTableBulkAction would call it
        // again after the redirect because Filament keeps the mounted action.
        $widget->mountTableBulkAction(AddSearchResultUrlBulkAction::class, collect([$result]));
        $this->assertSame(1, Product::count(), Product::all(['id', 'title', 'user_id'])->toJson());
        $url = Product::first()->urls()->with('store')->first();
        $this->assertNotNull($url);
        $this->assertSame('GBP', $url->store->currency);
        $this->assertEquals(379, $url->prices()->latest()->first()->price);
        $widget->assertRedirect(Product::first()->view_url);
    }
}
