<?php

namespace Tests\Feature\Services;

use App\Enums\ScraperService;
use App\Models\Store;
use App\Services\SearchOfferVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchOfferVerifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['search_offers.excluded_hosts' => ['ceneo.pl', 'facebook.com', 'youtube.com'],
            'search_offers.excluded_paths' => ['~/(?:lp|listing|collections|blog)(?:/|$)~i'],
            'search_offers.minimum_title_overlap' => 0.6]);
    }

    private function page(array $offer = [], array $product = [], string $body = ''): string
    {
        $data = array_replace(['@type' => 'Product', 'name' => 'Smartmi Evaporative Humidifier 3 Lite',
            'offers' => array_replace(['@type' => 'Offer', 'price' => '379.00', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock'], $offer)], $product);
        return '<html><head><script type="application/ld+json">'.json_encode($data).'</script></head><body>'.$body.'</body></html>';
    }

    public function test_page_structure_rather_than_a_global_domain_or_path_blacklist_decides_if_it_is_an_offer(): void
    {
        $verifier = app(SearchOfferVerifier::class);
        foreach (['https://www.ceneo.pl/176494915', 'https://m.facebook.com/video/1', 'https://youtube.com/watch?v=1',
            'https://shop.example.test/lp/smartmi', 'https://shop.example.test/collections/brand', 'https://allegro.pl/listing?string=smartmi'] as $url) {
            $this->assertTrue($verifier->permitsUrl($url), $url);
            $this->assertFalse($verifier->inspect($url, '<script type="application/ld+json">{"@type":"CollectionPage"}</script>')['verified_offer'], $url);
        }
        Http::assertNothingSent();
        $this->assertTrue($verifier->permitsUrl('https://ceneo.pl.shop.example.test/product/1'));
        $this->assertTrue($verifier->inspect('https://shop.example.test/lp/product/1', $this->page())['verified_offer']);
    }

    public function test_real_product_price_currency_and_explicit_stock_are_required(): void
    {
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1', $this->page());
        $this->assertTrue($result['verified_offer']);
        $this->assertSame(379.0, $result['price']);
        $this->assertSame('PLN', $result['price_currency']);
        $this->assertSame('in_stock', $result['availability']);
    }

    public function test_marketplace_catalogues_are_not_verified_as_direct_offers(): void
    {
        $verifier = app(SearchOfferVerifier::class);
        foreach ([
            'https://allegro.pl/produkt/example-product',
            'https://allegrolokalnie.pl/oferty/q/example-offer',
            'https://www.olx.pl/d/oferty/q-example/',
            'https://www.vinted.pl/catalog?search_text=example',
        ] as $url) {
            $result = $verifier->inspect($url, $this->page());
            $this->assertSame('non_offer_page', $result['verification_reason'], $url);
            $this->assertFalse($result['verified_offer'], $url);
        }

        foreach ([
            'https://allegro.pl/oferta/example-product-123456789',
            'https://allegrolokalnie.pl/oferta/example-offer',
            'https://www.olx.pl/d/oferta/example-product-CID99-IDabc.html',
            'https://www.vinted.pl/items/123456789-example-item',
        ] as $url) {
            $this->assertTrue($verifier->inspect($url, $this->page())['verified_offer'], $url);
        }
    }

    public function test_eltrox_like_out_of_stock_product_with_a_price_is_not_an_available_offer(): void
    {
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1',
            $this->page(['price' => '330.89', 'availability' => 'https://schema.org/OutOfStock'], body: '<div id="product-availability">Obecnie brak na stanie</div>'));
        $this->assertFalse($result['verified_offer']);
        $this->assertSame('out_of_stock', $result['availability']);
    }

    public function test_missing_stock_is_unknown_instead_of_assumed_in_stock(): void
    {
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1', $this->page(['availability' => null]));
        $this->assertFalse($result['verified_offer']);
        $this->assertSame('unknown_availability', $result['verification_reason']);
    }

    public function test_explicit_purchase_area_unavailability_overrides_stale_in_stock_schema(): void
    {
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1',
            $this->page(body: '<span class="product-availability">Niedostępny</span>'));
        $this->assertFalse($result['verified_offer']);
    }

    public function test_blog_numbers_and_related_product_prices_are_not_offers(): void
    {
        $html = '<html><h1>Review of Smartmi 3 Lite</h1><p>I would pay $1 for it.</p><span class="price">5.41</span></html>';
        $this->assertFalse(app(SearchOfferVerifier::class)->inspect('https://review.example.test/article', $html)['verified_offer']);
        $article = '<script type="application/ld+json">{"@type":"Article","headline":"Review"}</script>'.$this->page();
        $this->assertFalse(app(SearchOfferVerifier::class)->inspect('https://review.example.test/article', $article)['verified_offer']);
    }

    public function test_aggregate_and_multiple_variant_prices_are_rejected(): void
    {
        $aggregate = $this->page(product: ['offers' => ['@type' => 'AggregateOffer', 'lowPrice' => '1', 'priceCurrency' => 'PLN']]);
        $multiple = $this->page(product: ['offers' => [['@type' => 'Offer', 'price' => '1'], ['@type' => 'Offer', 'price' => '379']]]);
        foreach ([$aggregate, $multiple] as $html) {
            $this->assertFalse(app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1', $html)['verified_offer']);
        }
    }

    public function test_foreign_currency_is_preserved_instead_of_being_labelled_as_pln(): void
    {
        $result = app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1', $this->page(['price' => '51.77', 'priceCurrency' => 'GBP']));
        $this->assertTrue($result['verified_offer']);
        $this->assertSame('GBP', $result['price_currency']);
        $this->assertSame(51.77, $result['price']);
    }

    public function test_graph_offer_reference_is_resolved_for_the_single_product(): void
    {
        $html = '<script type="application/ld+json">'.json_encode(['@graph' => [
            ['@type' => 'Product', 'name' => 'Smartmi 3 Lite', 'offers' => ['@id' => '#offer']],
            ['@type' => 'Offer', '@id' => '#offer', 'price' => '379', 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock'],
        ]]).'</script>';
        $this->assertTrue(app(SearchOfferVerifier::class)->inspect('https://shop.example.test/p/1', $html)['verified_offer']);
    }

    public function test_another_product_generation_or_variant_is_not_a_match(): void
    {
        $v = app(SearchOfferVerifier::class);
        $q = 'SmartMi Nawilżacz powietrza Evaporative Humidifier 3 Lite';
        $this->assertTrue($v->matchesQuery($q, 'Inteligentny nawilżacz Smartmi Evaporative Humidifier 3 Lite'));
        $this->assertFalse($v->matchesQuery($q, 'Smartmi Evaporative Humidifier 3'));
        $this->assertFalse($v->matchesQuery($q, 'Smartmi Evaporative Humidifier 2 Lite'));
        $this->assertFalse($v->matchesQuery('Giorgio Beverly Hills Giorgio For Men 118 ml', 'Giorgio Beverly Hills Giorgio For Men 30 ml'));
        $this->assertTrue($v->matchesQuery('Giorgio Beverly Hills Giorgio For Men 118 ml', 'Giorgio Beverly Hills Giorgio For Men 118ml'));
        $this->assertFalse($v->matchesQuery('Giorgio Beverly Hills Giorgio For Men', 'Giorgio Beverly Hills Giorgio For Women'));
        $this->assertTrue($v->matchesQuery('Giorgio Beverly Hills Giorgio For Men', 'Giorgio Beverly Hills Giorgio for men woda toaletowa męska'));
    }

    public function test_ean_must_be_present_in_verified_product_identifiers(): void
    {
        $v = app(SearchOfferVerifier::class);
        $this->assertFalse($v->matchesQuery('5901234123457', 'Same name', ['5901234123464']));
        $this->assertTrue($v->matchesQuery('5901234123457', 'Same name', ['5901234123457']));
    }

    public function test_fresh_recheck_detects_stock_change_instead_of_using_page_cache(): void
    {
        Http::fake(['shop.example.test/*' => Http::sequence()->push($this->page())->push($this->page(['availability' => 'https://schema.org/OutOfStock']))]);
        $v = app(SearchOfferVerifier::class);
        $this->assertTrue($v->verifyUrl('https://shop.example.test/p/1')['verified_offer']);
        $this->assertFalse($v->verifyUrl('https://shop.example.test/p/1')['verified_offer']);
        Http::assertSentCount(2);
    }

    public function test_fetch_failure_is_not_product_availability(): void
    {
        Http::fake(['shop.example.test/*' => Http::response('Blocked', 403)]);
        $r = app(SearchOfferVerifier::class)->verifyUrl('https://shop.example.test/p/1');
        $this->assertFalse($r['verified_offer']);
        $this->assertSame('access_denied', $r['verification_reason']);
        $this->assertNull($r['availability']);
    }

    public function test_timeout_and_https_downgrade_have_different_diagnostic_reasons(): void
    {
        Http::fake([
            'shop.example.test/p/slow' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out'),
            'https://shop.example.test/p/downgrade' => Http::response('', 302, ['Location' => 'http://shop.example.test/p/downgrade']),
        ]);

        $verifier = app(SearchOfferVerifier::class);
        $this->assertSame('fetch_timeout', $verifier->verifyUrl('https://shop.example.test/p/slow')['verification_reason']);
        $this->assertSame('insecure_redirect', $verifier->verifyUrl('https://shop.example.test/p/downgrade')['verification_reason']);
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'http://'));
    }

    public function test_structured_microdata_can_supply_a_price_without_calling_the_browser(): void
    {
        Store::factory()->create([
            'domains' => [['domain' => 'shop.example.test']],
            'settings' => ['scraper_service' => ScraperService::Api->value, 'locale_settings' => ['locale' => 'pl_PL', 'currency' => 'PLN']],
        ]);
        $html = '<main itemscope itemtype="https://schema.org/Product"><h1 itemprop="name">Smartmi Humidifier 3 Lite</h1>'
            .'<meta itemprop="gtin13" content="6970403203459"><meta itemprop="mpn" content="HU519001EU">'
            .'<div itemprop="offers" itemscope itemtype="https://schema.org/Offer"><meta itemprop="price" content="599.00">'
            .'<meta itemprop="priceCurrency" content="PLN"><link itemprop="availability" href="https://schema.org/InStock"></div></main>';
        Http::fake(['shop.example.test/*' => Http::response($html)]);

        $result = app(SearchOfferVerifier::class)->verifyUrl('https://shop.example.test/p/1');
        $this->assertTrue($result['verified_offer']);
        $this->assertSame(599.0, $result['price']);
        $this->assertSame(['6970403203459'], $result['product_identifiers']);
        $this->assertSame('HU519001EU', $result['product_identity']['part_number']);
        Http::assertSentCount(1);
    }

    public function test_removed_product_page_with_stale_in_stock_metadata_is_not_an_offer(): void
    {
        Http::fake(['shop.example.test/*' => Http::response($this->page(), 404)]);
        $this->assertFalse(app(SearchOfferVerifier::class)->verifyUrl('https://shop.example.test/p/1')['verified_offer']);
    }
}
