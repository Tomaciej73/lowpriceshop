<?php

namespace Tests\Feature\Services;

use App\Console\Commands\DiscoverDueOffers;
use App\Enums\Statuses;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Jobs\DiscoverProductOffersJob;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Services\ProductOfferMonitor;
use App\Services\SearchOfferVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class AutoProductMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        $this->actingAs(User::factory()->create());
        config(['product_discovery.enabled' => true, 'product_discovery.default_enabled' => false,
            'product_discovery.minimum_interval_seconds' => 3600, 'product_discovery.interval_seconds' => 3600,
            'services.discovery.enabled' => false, 'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search']);
    }

    private function html(string $stock = 'InStock', string $title = 'Smartmi Evaporative Humidifier 3 Lite'): string
    {
        return '<meta property="og:title" content="'.$title.'"><meta property="og:price:amount" content="379"><script type="application/ld+json">'
            .json_encode(['@type' => 'Product', 'name' => $title, 'offers' => ['@type' => 'Offer', 'price' => '379', 'priceCurrency' => 'GBP', 'availability' => 'https://schema.org/'.$stock]]) .'</script>';
    }

    public function test_a_product_can_be_created_by_name_without_a_store_url(): void
    {
        Queue::fake();
        Livewire::test(CreateProduct::class)->fillForm([
            'title' => 'Smartmi Evaporative Humidifier 3 Lite', 'url' => null,
            'auto_discovery_enabled' => true, 'refresh_interval' => 7200,
        ])->call('create')->assertHasNoFormErrors();
        $product = Product::sole();
        $this->assertSame(auth()->id(), $product->user_id);
        $this->assertTrue($product->auto_discovery_enabled);
        $this->assertSame(7200, $product->refresh_interval);
        $this->assertSame(0, $product->urls()->count());
        Queue::assertPushed(DiscoverProductOffersJob::class, fn ($job) => $job->productId === $product->id && $job->queue === config('product_discovery.queue'));
        Http::assertNothingSent();
    }

    public function test_default_monitoring_assigns_an_hourly_price_interval_and_initial_search(): void
    {
        config(['product_discovery.default_enabled' => true]);
        $product = Product::factory()->create(['user_id' => auth()->id(), 'refresh_interval' => null]);
        $this->assertTrue($product->auto_discovery_enabled);
        $this->assertSame(3600, $product->refresh_interval);
        $this->assertNotNull($product->next_discovery_at);
    }

    public function test_scheduler_only_enqueues_due_active_verified_accounts_on_the_discovery_queue(): void
    {
        Queue::fake();
        $due = Product::factory()->create(['user_id' => auth()->id(), 'auto_discovery_enabled' => true]);
        $future = Product::factory()->create(['user_id' => auth()->id(), 'auto_discovery_enabled' => true]);
        $future->forceFill(['next_discovery_at' => now()->addHour()])->saveQuietly();
        Product::factory()->create(['user_id' => auth()->id(), 'auto_discovery_enabled' => true, 'paused' => true]);
        Product::factory()->create(['user_id' => auth()->id(), 'auto_discovery_enabled' => true, 'status' => Statuses::Archived]);
        Product::factory()->create(['user_id' => User::factory()->unverified()->create()->id, 'auto_discovery_enabled' => true]);
        $this->artisan(DiscoverDueOffers::COMMAND)->assertSuccessful();
        Queue::assertPushed(DiscoverProductOffersJob::class, 1);
        Queue::assertPushed(DiscoverProductOffersJob::class, fn ($job) => $job->productId === $due->id && $job->queue !== 'default');
    }

    public function test_monitor_adds_other_stores_automatically_and_does_not_duplicate_urls(): void
    {
        $product = Product::factory()->create(['title' => 'Smartmi Evaporative Humidifier 3 Lite', 'user_id' => auth()->id(), 'auto_discovery_enabled' => true]);
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => [
                ['url' => 'https://shop.example.test/p/available', 'title' => $product->title],
                ['url' => 'https://other.example.test/p/unavailable', 'title' => $product->title],
                ['url' => 'https://other.example.test/p/wrong', 'title' => $product->title],
            ]]),
            'shop.example.test/*' => Http::response($this->html()),
            'other.example.test/p/unavailable' => Http::response($this->html('OutOfStock')),
            'other.example.test/p/wrong' => Http::response($this->html(title: 'Smartmi Evaporative Humidifier 3')),
        ]);
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame(1, $result['added']);
        $url = $product->urls()->with('store')->sole();
        $this->assertSame('GBP', $url->store->currency);
        $this->assertSame($product->user_id, $url->store->user_id);
        $this->assertEquals(379, $url->prices()->sole()->price);
        $again = app(ProductOfferMonitor::class)->run($product->fresh(), force: true);
        $this->assertSame(0, $again['added']);
        $this->assertSame(1, $again['tracked']);
        $this->assertSame(1, $product->urls()->count());
        $this->assertTrue($product->fresh()->next_discovery_at->isFuture());
        $this->assertTrue($product->fresh()->next_check_at->isFuture());
    }

    public function test_hourly_tracked_price_checks_do_not_reuse_the_html_cache(): void
    {
        $store = Store::factory()->create(['domains' => [['domain' => 'shop.example.test']]]);
        $product = Product::factory()->create(['user_id' => auth()->id()]);
        $url = Url::factory()->create(['product_id' => $product->id, 'store_id' => $store->id, 'url' => 'https://shop.example.test/p/1']);
        Http::fake(['shop.example.test/*' => Http::sequence()->push($this->html())->push(str_replace('379', '349', $this->html()))]);
        $this->assertEquals(379, $url->scrape()['price']);
        $this->assertEquals(349, $url->scrape()['price']);
        Http::assertSentCount(2);
    }

    public function test_monitor_uses_backup_search_when_the_only_searxng_offer_is_already_tracked(): void
    {
        $user = auth()->user();
        $user->forceFill(['search_preferences' => ['countries' => ['PL'], 'language' => 'pl-PL']])->save();
        config([
            'services.search_fallback.order' => 'brave',
            'services.brave.base_url' => 'https://brave.example.test',
            'services.brave.api_key' => 'fixture-brave-key',
            'services.brave.monthly_limit' => 10,
        ]);
        $product = Product::factory()->create(['title' => 'Smartmi Evaporative Humidifier 3 Lite', 'user_id' => $user->id, 'auto_discovery_enabled' => true]);
        $tracked = 'https://shop.example.test/p/one';
        $another = 'https://other.example.test/p/two';
        $store = Store::factory()->create(['domains' => [['domain' => 'shop.example.test']], 'user_id' => $user->id]);
        Url::factory()->create(['product_id' => $product->id, 'store_id' => $store->id, 'url' => $tracked]);
        Http::fake([
            'searx.example.test/*' => Http::response([
                'results' => [['url' => $tracked, 'title' => $product->title]],
                'unresponsive_engines' => [['qwant', 'Access denied']],
            ]),
            'brave.example.test/*' => Http::response(['web' => ['results' => [['url' => $another, 'title' => $product->title]]]]),
            $tracked => Http::response($this->html()),
            $another => Http::response($this->html()),
        ]);

        $result = app(ProductOfferMonitor::class)->run($product);

        $this->assertSame(1, $result['tracked']);
        $this->assertSame(1, $result['added']);
        $this->assertEqualsCanonicalizing([$tracked, $another], $product->urls()->pluck('url')->all());
        $this->assertContains('brave', array_column($result['providers'], 'provider'));
    }

    public function test_pausing_a_product_during_a_search_prevents_import_and_preserves_the_pause(): void
    {
        $product = Product::factory()->create(['title' => 'Smartmi Evaporative Humidifier 3 Lite', 'user_id' => auth()->id(), 'auto_discovery_enabled' => true]);
        Http::fake(function ($request) use ($product) {
            if (str_contains($request->url(), 'searx.example.test')) {
                return Http::response(['results' => [['url' => 'https://shop.example.test/p/available', 'title' => $product->title]]]);
            }
            $product->fresh()->update(['paused' => true]);
            return Http::response($this->html());
        });
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame('superseded', $result['status']);
        $this->assertSame(0, $product->urls()->count());
        $this->assertTrue($product->fresh()->paused);
        $this->assertNull($product->fresh()->last_discovery_status);
    }

    public function test_ignored_offers_are_not_readded_and_the_candidate_budget_is_respected(): void
    {
        config(['product_discovery.max_candidates' => 2]);
        $product = Product::factory()->create(['title' => 'Smartmi Evaporative Humidifier 3 Lite', 'user_id' => auth()->id(),
            'auto_discovery_enabled' => true, 'ignored_urls' => ['https://shop.example.test/p/ignored']]);
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => array_map(fn ($name) => [
                'url' => 'https://shop.example.test/p/'.$name, 'title' => $product->title,
            ], ['ignored', 'available', 'over-budget'])]),
            'shop.example.test/*' => Http::response($this->html()),
        ]);
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame(1, $result['added']);
        $this->assertSame('https://shop.example.test/p/available', $product->urls()->sole()->url);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'over-budget'));
    }

    public function test_changing_the_interval_during_a_search_keeps_the_new_deadline(): void
    {
        $product = Product::factory()->create(['title' => 'Smartmi Evaporative Humidifier 3 Lite', 'user_id' => auth()->id(),
            'auto_discovery_enabled' => true, 'refresh_interval' => 7200]);
        Http::fake(function ($request) use ($product) {
            if (str_contains($request->url(), 'searx.example.test')) {
                return Http::response(['results' => [['url' => 'https://shop.example.test/p/available', 'title' => $product->title]]]);
            }
            $product->fresh()->update(['refresh_interval' => 3600]);
            return Http::response($this->html());
        });
        $this->assertSame('superseded', app(ProductOfferMonitor::class)->run($product)['status']);
        $this->assertSame(3600, $product->fresh()->refresh_interval);
        $this->assertTrue($product->fresh()->next_discovery_at->lessThanOrEqualTo(now()));
        $this->assertSame(0, $product->urls()->count());
    }

    public function test_unavailable_provider_is_recorded_and_retried_on_the_next_interval(): void
    {
        $product = Product::factory()->create(['user_id' => auth()->id(), 'auto_discovery_enabled' => true]);
        Http::fake(['searx.example.test/*' => Http::response([], 503)]);
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame('provider_unavailable', $result['status']);
        $this->assertSame(0, $result['added']);
        $this->assertTrue($product->fresh()->next_discovery_at->isFuture());
        $this->assertNotNull($product->fresh()->last_discovery_at);
    }

    public function test_model_suffix_spacing_is_accepted_and_no_accessory_blacklist_is_imposed(): void
    {
        $verifier = app(SearchOfferVerifier::class);
        $this->assertTrue($verifier->matchesQuery('Smartmi Evaporative Humidifier 3 Lite', 'Smartmi Evaporative Humidifier 3Lite'));
        $this->assertTrue($verifier->matchesQuery('Smartmi Evaporative Humidifier 3 Lite', 'Filtr do Smartmi Evaporative Humidifier 3 Lite'));
        $this->assertFalse($verifier->matchesQuery('Smartmi Evaporative Humidifier 3 Lite biały', 'Smartmi Evaporative Humidifier 3 Lite czarny'));
        $this->assertTrue($verifier->matchesQuery('Smartmi Evaporative Humidifier 3 Lite biały', 'Smartmi Evaporative Humidifier 3 Lite white'));
    }
}
