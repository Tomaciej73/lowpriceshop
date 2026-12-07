<?php

namespace Tests\Feature\Services;

use App\Filament\Resources\ProductResource\Actions\AddSearchResultUrlBulkAction;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Models\User;
use App\Services\SearchFallbackService;
use App\Services\SearchOfferVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ExternalOfferReadingTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Kiprun Kipcore 42';

    private const string OFFER = 'https://sports.example.test/p/kiprun-kipcore-42';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'cenowiec.ai_enabled' => false,
            'services.discovery.enabled' => false,
            'services.searxng.enabled' => false,
            'services.brave.api_key' => null,
            'services.tavily.api_key' => null,
            'services.exa.api_key' => 'exa-test',
            'services.exa.base_url' => 'https://exa.example.test',
            'services.exa.monthly_limit' => 10,
            'services.grok.api_key' => null,
        ]);
    }

    public function test_a_blocked_page_can_be_verified_through_exa_including_the_size_and_currency(): void
    {
        $user = User::factory()->create(['search_preferences' => ['providers' => [], 'countries' => ['PL']]]);
        $this->actingAs($user);
        $product = Product::factory()->create(['user_id' => $user->id, 'title' => self::TITLE]);
        Http::fake([
            self::OFFER => Http::response('Access denied', 403),
            'exa.example.test/contents' => Http::response($this->contents(
                "# Kiprun Kipcore\nRozmiar: 42\nKolor: Czarny\nAktualna cena 159,99 zł Poprzednia cena 199,99 zł\nDostępność: Dostępny",
            )),
        ]);

        (new CacheSearchResults(self::OFFER, productId: $product->id))->handle();

        $offer = $product->offerSearches()->sole()->offers[0];
        $this->assertSame(self::OFFER, $offer['url']);
        $this->assertEquals(159.99, $offer['price']);
        $this->assertSame('PLN', $offer['price_currency']);
        $this->assertSame('in_stock', $offer['availability']);
        $this->assertEquals(['color' => 'Czarny', 'size' => '42', 'read_source' => 'Exa'], $offer['product_identity']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://exa.example.test/contents'
            && $request['urls'] === [self::OFFER] && $request['maxAgeHours'] === 0);
        Http::assertSentCount(2);
        $this->assertSame(9, app(SearchFallbackService::class)->statuses()['exa']['remaining']);

        $result = UrlResearch::query()->where('url', self::OFFER)->sole();
        Livewire::test(CreateViaSearchTable::class, ['searchQuery' => self::OFFER, 'product' => $product])
            ->assertCanSeeTableRecords([$result])
            ->callTableBulkAction(AddSearchResultUrlBulkAction::class, [$result]);
        $this->assertEquals(159.99, $product->urls()->sole()->prices()->sole()->getAttribute('price'));
        $this->assertSame(8, app(SearchFallbackService::class)->statuses()['exa']['remaining']);
    }

    public function test_a_cached_copy_or_variant_picker_cannot_confirm_stock(): void
    {
        Http::fake([
            self::OFFER => Http::response('Access denied', 403),
            'exa.example.test/contents' => Http::sequence()
                ->push($this->contents("# Kiprun Kipcore\nRozmiar: 42\nCena: 159,99 zł\nDostępność: Dostępny", 'cached'))
                ->push($this->contents("# Kiprun Kipcore\nWybierz rozmiar\nCena: 159,99 zł\nDostępność: Dostępny")),
        ]);

        $verifier = app(SearchOfferVerifier::class);
        $this->assertSame('access_denied', $verifier->verifyWithExa(self::OFFER)['verification_reason']);
        $result = $verifier->verifyWithExa(self::OFFER);
        $this->assertFalse($result['verified_offer']);
        $this->assertNull($result['availability']);
        $this->assertEquals(159.99, $result['price']);
    }

    public function test_monitoring_only_records_the_price_of_the_tracked_variant(): void
    {
        $product = Product::factory()->create(['title' => self::TITLE]);
        $store = Store::factory()->create([
            'domains' => [['domain' => 'sports.example.test']],
            'settings' => ['locale_settings' => ['currency' => 'PLN', 'locale' => 'pl']],
        ]);
        $tracked = Url::factory()->create([
            'product_id' => $product->id, 'store_id' => $store->id, 'url' => self::OFFER, 'variant' => ['values' => ['42']],
        ]);
        Http::fake([
            self::OFFER => Http::response('Access denied', 403),
            'exa.example.test/contents' => Http::sequence()
                ->push($this->contents("# Kiprun Kipcore\nRozmiar: 43\nCena: 129,99 zł\nDostępność: Dostępny"))
                ->push($this->contents("# Kiprun Kipcore\nRozmiar: 42\nCena: 159,99 zł\nDostępność: Dostępny")),
        ]);

        $this->assertNull($tracked->updatePrice());
        $this->assertSame(0, $tracked->prices()->count());
        $tracked->refresh()->updatePrice();
        $this->assertEquals(159.99, $tracked->prices()->sole()->getAttribute('price'));
    }

    public function test_pending_url_with_a_selected_size_can_start_monitoring_through_exa(): void
    {
        $product = Product::factory()->create(['title' => self::TITLE]);
        $pending = Url::factory()->create([
            'product_id' => $product->id, 'store_id' => null, 'url' => self::OFFER, 'variant' => ['values' => ['42']],
        ]);
        Http::fake([
            self::OFFER => Http::response('Access denied', 403),
            'exa.example.test/contents' => Http::response($this->contents("# Kiprun Kipcore\nRozmiar: 42\nCena: 159,99 zł\nDostępność: Dostępny")),
        ]);

        $pending->updatePrice();

        $this->assertSame('PLN', $pending->refresh()->store->currency);
        $this->assertEquals(159.99, $pending->prices()->sole()->getAttribute('price'));
    }

    public function test_manual_search_reaches_grok_after_brave_and_checks_cited_offers_in_the_store(): void
    {
        $user = User::factory()->create(['search_preferences' => ['countries' => ['ALL'], 'providers' => ['searxng']]]);
        $this->actingAs($user);
        $product = Product::factory()->create(['user_id' => $user->id, 'title' => 'iPhone 14 Pro']);
        $brave = 'https://pl.example.test/p/iphone-14-pro';
        $grok = 'https://us.example.test/p/iphone-14-pro-128gb';
        config([
            'services.exa.api_key' => null,
            'services.brave.api_key' => 'brave-test',
            'services.brave.base_url' => 'https://brave.example.test',
            'services.brave.monthly_limit' => 5,
            'services.grok.api_key' => 'grok-test',
            'services.grok.base_url' => 'https://grok.example.test/v1',
            'services.grok.monthly_limit' => 1,
        ]);
        Http::fake([
            'brave.example.test/*' => Http::response(['web' => ['results' => [['title' => 'iPhone 14 Pro', 'url' => $brave]]]]),
            'grok.example.test/v1/responses' => Http::response(['output' => [
                ['type' => 'web_search_call', 'status' => 'completed'],
                ['type' => 'message', 'content' => [[
                    'type' => 'output_text',
                    'text' => '1 USD at https://uncited.example.test/p/iphone-14-pro',
                    'annotations' => [['type' => 'url_citation', 'url' => $grok, 'title' => '1']],
                ]]],
            ]]),
            $grok => Http::response($this->merchantPage('iPhone 14 Pro 128 GB', 550, 'USD')),
            $brave => Http::response($this->merchantPage('iPhone 14 Pro', 2300, 'PLN')),
        ]);

        (new CacheSearchResults($product->title, productId: $product->id))->handle();

        $offers = $product->offerSearches()->sole()->offers;
        $this->assertSame([$brave, $grok], array_column($offers, 'url'));
        $this->assertSame(['PLN', 'USD'], array_column($offers, 'price_currency'));
        $this->assertEquals([2300, 550], array_column($offers, 'price'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://grok.example.test/v1/responses'
            && $request->hasHeader('Authorization', 'Bearer grok-test') && $request['tools'] === [['type' => 'web_search']]);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'uncited.example.test'));
        $this->assertSame('quota_exhausted', app(SearchFallbackService::class)->search('grok', 'another product')['status']);
    }

    private function contents(string $text, string $source = 'crawled'): array
    {
        return [
            'results' => [['url' => self::OFFER, 'title' => 'Kiprun Kipcore', 'text' => $text]],
            'statuses' => [['id' => self::OFFER, 'status' => 'success', 'source' => $source]],
        ];
    }

    private function merchantPage(string $name, int $price, string $currency): string
    {
        return '<script type="application/ld+json">'.json_encode([
            '@type' => 'Product', 'name' => $name, 'offers' => [
                '@type' => 'Offer', 'price' => $price, 'priceCurrency' => $currency,
                'availability' => 'https://schema.org/InStock',
            ],
        ], JSON_THROW_ON_ERROR).'</script>';
    }
}
