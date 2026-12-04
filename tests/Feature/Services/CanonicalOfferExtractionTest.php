<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Livewire\SearchLog;
use App\Models\User;
use App\Services\OfferUrl;
use App\Services\SchemaOrgService;
use App\Services\SearchLeadExtractor;
use App\Services\SearchOfferVerifier;
use App\Services\SearchPreferences;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class CanonicalOfferExtractionTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Smartmi Evaporative Humidifier 3 Lite';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.discovery.enabled' => false, 'services.searxng.enabled' => true, 'services.searxng.url' => 'https://searx.example.test/search']);
    }

    private function script(array $node): string
    {
        return '<script type="application/ld+json">'.json_encode($node).'</script>';
    }

    private function product(string $gtin = '6970403203459'): array
    {
        return ['@type' => 'Product', 'name' => self::TITLE, 'gtin13' => $gtin,
            'offers' => ['@type' => 'Offer', 'price' => '379', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock']];
    }

    public function test_duplicate_json_ld_fragments_form_one_product_and_the_tracking_parser_reads_the_same_fields(): void
    {
        // Shape observed in Shoper: independent fragments share the same @id.
        $nodes = [
            ['@id' => '/p/smartmi', '@type' => 'http://schema.org/Product', 'offers' => ['@id' => '/p/smartmi', '@type' => 'Offer']],
            ['@id' => '/p/smartmi', 'name' => self::TITLE],
            ['@id' => '/p/smartmi', 'offers' => ['price' => 384, 'priceCurrency' => 'PLN']],
            ['@id' => '/p/smartmi', 'offers' => ['availability' => 'https://schema.org/OutOfStock']],
            ['@id' => '/p/smartmi', '@type' => 'Product', 'gtin13' => '6970403203459'],
        ];
        $html = implode('', array_map($this->script(...), $nodes));
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/smartmi', $html);
        $this->assertSame(self::TITLE, $result['title']);
        $this->assertEquals(384, $result['price']);
        $this->assertSame('unavailable', $result['verification_reason']);
        $this->assertFalse($result['verified_offer']);
        $this->assertSame('384', SchemaOrgService::parseSchemaOrg(collect($nodes), 'price', 'https://shop.example.test/p/smartmi'));
        $this->assertSame(self::TITLE, SchemaOrgService::parseSchemaOrg(collect($nodes), 'title', 'https://shop.example.test/p/smartmi'));
    }

    public function test_the_main_product_is_selected_instead_of_a_cheaper_recommended_xiaomi_model(): void
    {
        $main = $this->product() + ['@id' => '#main', 'url' => 'https://shop.example.test/p/main'];
        $recommendation = ['@id' => '#other', '@type' => 'Product', 'name' => 'Xiaomi Humidifier 2',
            'offers' => ['@type' => 'Offer', 'price' => '1', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock']];
        $html = $this->script(['@graph' => [$recommendation, ['@type' => 'WebPage', 'mainEntity' => ['@id' => '#main']], $main,
            ['@type' => 'ItemList', 'name' => 'Recommended products']]]);
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/main', $html);
        $this->assertTrue($result['verified_offer']);
        $this->assertSame(self::TITLE, $result['title']);
        $this->assertEquals(379, $result['price']);
    }

    public function test_comparison_pages_provide_merchant_redirects_and_do_not_spend_the_budget_on_images(): void
    {
        config(['search_offers.max_linked_candidates' => 1]);
        $html = $this->script(['@type' => 'Product', 'name' => self::TITLE, 'offers' => ['@type' => 'AggregateOffer', 'offerCount' => 17, 'lowPrice' => 1, 'highPrice' => 999, 'priceCurrency' => 'PLN']]);
        $html .= '<p>'.self::TITLE.' <a href="https://image.example.test/picture.webp">Zdjęcie</a><a href="https://image.example.test/asset" itemprop="image">Zdjęcie</a></p>';
        $html .= '<a class="go-to-shop" href="/Click/Offer/?e=opaque-merchant-token">Do sklepu</a>';
        $links = app(SearchLeadExtractor::class)->links($html, 'https://comparison.example.test/p/1', self::TITLE, new SearchPreferences);
        $this->assertCount(1, $links);
        $this->assertSame('https://comparison.example.test/Click/Offer/?e=opaque-merchant-token', $links[0]['url']);
        $this->assertFalse(app(SearchOfferVerifier::class)->inspect('https://comparison.example.test/p/1', $html)['verified_offer']);
    }

    public function test_redirected_results_are_deduplicated_and_expose_the_canonical_direct_offer_url(): void
    {
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://redirect.example.test/go', 'title' => self::TITLE], ['url' => 'https://shop.example.test/p/main?utm_source=search', 'title' => self::TITLE]]]),
            'redirect.example.test/*' => Http::response('', 302, ['Location' => 'https://shop.example.test/p/main']),
            'shop.example.test/*' => Http::response('<link rel="canonical" href="https://shop.example.test/p/main">'.$this->script($this->product()))]);
        $service = SearchService::new()->build(self::TITLE);
        $this->assertSame(['https://shop.example.test/p/main'], $service->getCachedResultUrls());
        $this->assertCount(1, $service->getResults());
    }

    public function test_canonical_urls_preserve_variant_parameters_and_discard_only_tracking(): void
    {
        $url = 'https://shop.example.test/p/main?size=large&variant=white&utm_source=search#photos';
        $canonical = OfferUrl::canonical(new Crawler('<link rel="canonical" href="/p/main">'), $url);
        $this->assertSame('https://shop.example.test/p/main?size=large&variant=white', $canonical);
        $this->assertFalse(OfferUrl::isPage('https://image.example.test/Smartmi-3-Lite.jpg?width=900'));
        $this->assertTrue(OfferUrl::isListing('https://allegro.pl/listing?string=smartmi'));
        $this->assertTrue(OfferUrl::isListing('https://allegro.pl/produkt/smartmi-product-id'));
        $this->assertFalse(OfferUrl::isListing('https://allegro.pl/oferta/smartmi-19003167061'));
    }

    public function test_equal_names_with_different_eans_are_not_the_same_offer(): void
    {
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://other.example.test/p/1', 'title' => self::TITLE]]]),
            'source.example.test/*' => Http::response($this->script($this->product())),
            'other.example.test/*' => Http::response($this->script($this->product('5900000000000')))]);
        $service = SearchService::new()->build('https://source.example.test/p/1');
        $this->assertSame(['https://source.example.test/p/1'], $service->getCachedResultUrls());
        $this->assertSame([], $service->getCachedLeads());
    }

    public function test_image_responses_without_an_extension_are_not_displayed_as_product_leads(): void
    {
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => 'https://image.example.test/render?product=1', 'title' => self::TITLE]]]),
            'image.example.test/*' => Http::response('binary fixture', 200, ['Content-Type' => 'image/jpeg'])]);
        $service = SearchService::new()->build(self::TITLE);
        $this->assertSame([], $service->getCachedLeads());
        $this->assertSame([], $service->getCachedResultUrls());
    }

    public function test_full_urls_are_visible_in_results_and_progress_without_an_ellipsis(): void
    {
        $url = 'https://shop.example.test/p/'.str_repeat('long-product-name-', 12).'3-lite';
        Http::fake(['searx.example.test/*' => Http::response(['results' => [['url' => $url, 'title' => self::TITLE]]]),
            'shop.example.test/*' => Http::response($this->script($this->product()))]);
        SearchService::new()->build(self::TITLE);
        $widget = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::TITLE]);
        $this->assertStringContainsString($url, (new Crawler($widget->html()))->filter('a[href="'.$url.'"]')->last()->text());
        $message = 'Analyzing a product with a title that is intentionally longer than eighty characters: '.str_repeat('details ', 20);
        $log = Livewire::test(SearchLog::class, ['messages' => [['message' => $message, 'timestamp' => now()->toDateTimeString(), 'data' => ['subtitle' => $url]], ['message' => 'Completed', 'timestamp' => now()->toDateTimeString()]], 'complete' => true]);
        $this->assertStringContainsString(trim($message), (new Crawler($log->html()))->text());
        $this->assertSame($url, (new Crawler($log->html()))->filter('a[href="'.$url.'"]')->text());
    }
}
