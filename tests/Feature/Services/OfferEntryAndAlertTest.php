<?php

namespace Tests\Feature\Services;

use App\Enums\CheckFailureReason;
use App\Enums\Role;
use App\Enums\StockStatus;
use App\Events\PriceCreatedEvent;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Jobs\DiscoverProductOffersJob;
use App\Listeners\PriceCreatedListener;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Notifications\LowerOfferNotification;
use App\Notifications\PriceAlertNotification;
use App\Notifications\StockAlertNotification;
use App\Services\ProductOfferMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/** URL and name are equivalent entry points; synchronization alone is not an alert. */
class OfferEntryAndAlertTest extends TestCase
{
    use RefreshDatabase;

    private const string TITLE = 'Smartmi Evaporative Humidifier 3 Lite';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Cache::flush();
        Http::preventStrayRequests();
        Notification::fake();
        $this->actingAs(User::factory()->create(['role' => Role::Admin]));
        config(['product_discovery.enabled' => true, 'product_discovery.default_enabled' => true,
            'services.discovery.enabled' => false, 'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search']);
    }

    private function offerHtml(float $price, string $currency = 'GBP', string $availability = 'InStock'): string
    {
        return '<meta property="og:title" content="'.self::TITLE.'">'
            .'<meta property="og:price:amount" content="'.$price.'">'
            .'<meta property="og:image" content="https://cdn.example.test/product.png">'
            .'<script type="application/ld+json">'.json_encode([
                '@type' => 'Product', 'name' => self::TITLE, 'offers' => ['@type' => 'Offer',
                    'price' => $price, 'priceCurrency' => $currency, 'availability' => 'https://schema.org/'.$availability],
            ]).'</script>';
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create(array_merge([
            'title' => self::TITLE, 'user_id' => auth()->id(), 'notify_price' => null,
            'notify_price_currency' => 'GBP',
            'notify_percent' => null, 'notify_on_change' => false, 'auto_discovery_enabled' => true,
        ], $attributes));
    }

    private function listing(Product $product, string $host = 'seed.example.test', string $currency = 'GBP'): Url
    {
        $store = Store::factory()->create(['name' => $host, 'domains' => [['domain' => $host]],
            'settings' => ['locale_settings' => ['locale' => 'en_GB', 'currency' => $currency]]]);
        $store->update(['scrape_strategy' => array_merge($store->scrape_strategy->toArray(), [
            'availability' => ['type' => 'schema_org', 'value' => 'offers.availability'],
        ])]);

        return Url::factory()->for($store)->for($product)->create(['url' => 'https://'.$host.'/p/available']);
    }

    private function fakeSearch(array $prices, string $currency = 'GBP'): void
    {
        Http::fake(function ($request) use ($prices, $currency) {
            if (parse_url($request->url(), PHP_URL_HOST) === 'searx.example.test') {
                return Http::response(['results' => collect($prices)->map(fn ($price, $host) => [
                    'url' => 'https://'.$host.'/p/available', 'title' => self::TITLE,
                ])->values()->all()]);
            }
            $host = parse_url($request->url(), PHP_URL_HOST);
            $this->assertArrayHasKey($host, $prices, 'Unexpected external request in an isolated test.');

            return Http::response($this->offerHtml($prices[$host], $currency));
        });
    }

    public function test_url_without_a_name_reads_source_details_and_starts_cross_store_discovery(): void
    {
        Queue::fake();
        $store = Store::factory()->create(['domains' => [['domain' => 'seed.example.test']]]);
        Http::fake(['seed.example.test/*' => Http::response($this->offerHtml(379))]);
        Livewire::test(CreateProduct::class)->fillForm([
            'url' => 'https://seed.example.test/p/available', 'title' => null,
            'auto_discovery_enabled' => true, 'refresh_interval' => 7200,
        ])->call('create')->assertHasNoFormErrors();

        $product = Product::sole();
        $source = $product->urls()->sole();
        $this->assertSame(self::TITLE, $product->title);
        $this->assertSame(auth()->id(), $product->user_id);
        $this->assertSame('https://cdn.example.test/product.png', $product->image);
        $this->assertSame('https://seed.example.test/p/available', $source->url);
        $this->assertSame($store->id, $source->store_id);
        $this->assertEquals(379, $source->prices()->sole()->price);
        $this->assertTrue($product->auto_discovery_enabled);
        $this->assertSame(7200, $product->refresh_interval);
        Queue::assertPushed(DiscoverProductOffersJob::class, fn ($job) => $job->productId === $product->id);

        $this->fakeSearch(['second.example.test' => 349]);
        $result = app(ProductOfferMonitor::class)->run($product->fresh());
        $this->assertSame(1, $result['added']);
        $this->assertSame(2, $product->urls()->count());
        Http::assertSent(fn ($request) => parse_url($request->url(), PHP_URL_HOST) === 'searx.example.test'
            && str_contains(urldecode($request->url()), self::TITLE));
        Notification::assertNothingSent();
    }

    public function test_a_name_or_a_url_is_required(): void
    {
        Queue::fake();
        Livewire::test(CreateProduct::class)->fillForm(['url' => null, 'title' => null])
            ->call('create')->assertHasFormErrors(['url', 'title']);
        $this->assertSame(0, Product::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_named_product_can_be_created_with_an_offer_that_has_no_readable_price(): void
    {
        Queue::fake();
        $url = 'https://blocked.example.test/p/smartmi-3-lite';
        Http::fake(['blocked.example.test/*' => Http::response('Access denied', 403)]);

        Livewire::test(CreateProduct::class)->fillForm([
            'title' => self::TITLE, 'url' => $url, 'create_store' => true, 'auto_discovery_enabled' => false,
        ])->call('create')->assertHasNoFormErrors();

        $product = Product::sole();
        $offer = $product->urls()->sole();
        $this->assertSame(self::TITLE, $product->title);
        $this->assertSame($url, $offer->url);
        $this->assertNull($offer->store_id);
        $this->assertSame(0, $offer->prices()->count());
        Notification::assertNothingSent();
    }

    public function test_a_denied_offer_keeps_its_size_and_can_be_read_on_a_later_check(): void
    {
        $address = 'https://blocked.example.test/p/shoes';
        $body = null;
        Http::fake([$address => function () use (&$body) {
            return $body === null ? Http::response('Access denied', 403) : Http::response($body);
        }]);

        Livewire::test(CreateProduct::class)->fillForm([
            'title' => 'Running shoes', 'url' => $address, 'create_store' => true,
            'variant' => ['values' => ['42']], 'auto_discovery_enabled' => false,
        ])->call('create')->assertHasNoFormErrors();

        $offer = Product::sole()->urls()->sole();
        $this->assertNull($offer->store_id);
        $this->assertSame(['values' => ['42']], $offer->variant);
        Livewire::test(ProductUrlStats::class, ['record' => $offer->product])
            ->assertSeeText('Waiting for the first price')->assertSeeText('42');
        $this->assertNull($offer->updatePrice());
        $this->assertSame(CheckFailureReason::AccessDenied, $offer->fresh()->last_check_reason);
        $this->assertSame(0, $offer->prices()->count());

        $body = $this->offerHtml(379, 'USD');
        $this->assertNull($offer->fresh()->updatePrice());
        $this->assertSame(0, $offer->prices()->count());

        $body .= '<script type="application/ld+json">'.json_encode([
            '@type' => 'ProductGroup', 'name' => 'Running shoes', 'variesBy' => ['https://schema.org/size'],
            'hasVariant' => [[
                '@type' => 'Product', 'size' => '42', 'sku' => 'RUN-42',
                'offers' => ['@type' => 'Offer', 'price' => 349, 'priceCurrency' => 'USD', 'availability' => 'https://schema.org/InStock'],
            ]],
        ]).'</script>';

        $offer->fresh()->updatePrice();

        $this->assertNotNull($offer->fresh()->store_id);
        $this->assertSame(349.0, (float) $offer->prices()->sole()->price);
        Notification::assertNothingSent();
    }

    public function test_threshold_baseline_and_identical_checks_are_silent_but_real_drops_alert_once(): void
    {
        $url = $this->listing($this->product(['notify_price' => 500]));
        $url->updatePrice(379);
        $url->updatePrice(379);
        $url->updatePrice(379);
        Notification::assertNothingSent();

        $changed = $url->updatePrice(349);
        Notification::assertSentTo(auth()->user(), PriceAlertNotification::class, 1);
        $this->assertTrue($changed->fresh()->notified);
        $url->updatePrice(349);
        app(PriceCreatedListener::class)->handle(new PriceCreatedEvent($changed));
        Notification::assertSentTo(auth()->user(), PriceAlertNotification::class, 1);
        $this->assertSame(5, $url->prices()->count(), 'Silent checks must still retain history.');

        // Even when all checks share a timestamp, ordering by the reading ID is stable.
        $url->updatePrice(329);
        Notification::assertSentTo(auth()->user(), PriceAlertNotification::class, 2);
    }

    public function test_an_increase_below_a_target_is_silent_unless_any_change_is_enabled(): void
    {
        $url = $this->listing($this->product(['notify_price' => 500]));
        $url->updatePrice(349);
        $url->updatePrice(379);
        Notification::assertNothingSent();
        $url->product->update(['notify_on_change' => true]);
        $url->updatePrice(399);
        Notification::assertSentTo(auth()->user(), PriceAlertNotification::class, 1);
    }

    public function test_configuration_recalculation_without_a_shop_change_does_not_alert(): void
    {
        $url = $this->listing($this->product(['notify_price' => 500, 'notify_on_change' => true]));
        $url->updatePrice(379);
        $url->store->update(['settings' => array_merge($url->store->settings,
            ['price_adjustments' => ['shipping_cost' => 10]])]);
        $url->updatePrice(379);
        $this->assertEquals(389, $url->prices()->latest('id')->first()->price);
        Notification::assertNothingSent();
    }

    public function test_importing_initial_offers_is_silent_even_below_the_target(): void
    {
        $product = $this->product(['notify_price' => 500, 'notify_on_change' => true]);
        $this->fakeSearch(['first.example.test' => 349, 'second.example.test' => 329]);
        $result = app(ProductOfferMonitor::class)->run($product);
        $this->assertSame(2, $result['added']);
        $this->assertFalse($result['alert_sent']);
        Notification::assertNothingSent();
    }

    public function test_multiple_new_stores_send_one_alert_only_for_the_new_best_offer(): void
    {
        $product = $this->product(['notify_price' => 500]);
        $this->listing($product)->updatePrice(379);
        $this->fakeSearch(['first.example.test' => 349, 'second.example.test' => 329, 'third.example.test' => 339]);
        $result = app(ProductOfferMonitor::class)->run($product->fresh());
        $this->assertSame(3, $result['added']);
        $this->assertTrue($result['alert_sent']);
        Notification::assertSentTo(auth()->user(), LowerOfferNotification::class, 1);
        Notification::assertNotSentTo(auth()->user(), PriceAlertNotification::class);
        Notification::assertSentTo(auth()->user(), LowerOfferNotification::class, function ($notification, $channels) {
            $data = $notification->toArray(auth()->user());
            $this->assertSame('Second.example.test', $data['storeName']);
            $this->assertStringContainsString('seed.example.test', $data['summary']);
            $this->assertStringContainsString('379.00', $data['summary']);
            $this->assertStringContainsString('329.00', $data['summary']);
            $this->assertStringContainsString('/products/', $data['productUrl']);
            return true;
        });
        $again = app(ProductOfferMonitor::class)->run($product->fresh(), force: true);
        $this->assertSame(0, $again['added']);
        $this->assertFalse($again['alert_sent']);
        Notification::assertCount(1);
    }

    public function test_new_equal_or_more_expensive_offers_do_not_alert(): void
    {
        $product = $this->product(['notify_on_change' => true]);
        $this->listing($product)->updatePrice(329);
        $this->fakeSearch(['first.example.test' => 349, 'second.example.test' => 329]);
        $result = app(ProductOfferMonitor::class)->run($product->fresh());
        $this->assertSame(2, $result['added']);
        $this->assertFalse($result['alert_sent']);
        Notification::assertNothingSent();
    }

    public function test_cheaper_discovery_respects_disabled_alerts(): void
    {
        $product = $this->product();
        $this->listing($product)->updatePrice(379);
        $this->fakeSearch(['first.example.test' => 349]);
        $result = app(ProductOfferMonitor::class)->run($product->fresh());
        $this->assertSame(1, $result['added']);
        $this->assertFalse($result['alert_sent']);
        Notification::assertNothingSent();
    }

    public function test_discovery_does_not_compare_prices_in_different_currencies_without_conversion(): void
    {
        $mixed = $this->product(['notify_on_change' => true]);
        $this->listing($mixed, 'base.example.test')->updatePrice(379);
        $this->fakeSearch(['euro.example.test' => 299], 'EUR');
        $result = app(ProductOfferMonitor::class)->run($mixed->fresh());
        $this->assertSame(1, $result['added']);
        $this->assertFalse($result['alert_sent']);
        Notification::assertNothingSent();
    }

    public function test_identical_stock_checks_are_silent_and_back_in_stock_alerts_once(): void
    {
        $url = $this->listing($this->product(['notify_in_stock' => true]));
        $url->updatePrice(379, ['price' => 379, 'availability' => 'OutOfStock']);
        $url->updatePrice(379, ['price' => 379, 'availability' => 'OutOfStock']);
        Notification::assertNothingSent();
        $url->updatePrice(379, ['price' => 379, 'availability' => 'InStock']);
        $url->updatePrice(379, ['price' => 379, 'availability' => 'InStock']);
        Notification::assertSentTo(auth()->user(), StockAlertNotification::class, 1);
        Notification::assertNotSentTo(auth()->user(), PriceAlertNotification::class);
    }

    public function test_a_product_check_sends_one_availability_alert_for_three_returning_offers(): void
    {
        $product = $this->product(['notify_in_stock' => true]);
        $listings = collect(['x-kom.example.test', 'morele.example.test', 'eltrox.example.test'])
            ->map(fn (string $host): Url => $this->listing($product, $host));
        $listings->each->update(['availability' => StockStatus::OutOfStock]);
        $this->fakeSearch([
            'x-kom.example.test' => 379,
            'morele.example.test' => 375,
            'eltrox.example.test' => 360,
        ]);

        $this->assertTrue($product->updatePrices()->isEmpty());
        $this->assertTrue($product->fresh()->updatePrices()->isEmpty());

        $user = auth()->user();
        Notification::assertSentToTimes($user, StockAlertNotification::class, 1);
        $notification = Notification::sent($user, StockAlertNotification::class)->sole();
        $links = $listings->map(fn (Url $listing): string => $listing->buy_url)->all();
        $this->assertSame($links, array_column($notification->toArray($user)['offers'], 'url'));

        app()->setLocale('pl');
        $message = $notification->toMail($user);
        $html = (string) app(Markdown::class)->theme($message->theme)->render($message->markdown, $message->data());
        foreach ($links as $link) {
            $this->assertStringContainsString('href="'.$link.'"', $html);
        }
        $this->assertStringContainsString('wrócił do sprzedaży w sklepach', $html);
    }

    public function test_only_selected_offers_that_return_in_each_check_are_reported(): void
    {
        $product = $this->product(['notify_in_stock' => false]);
        $first = $this->listing($product, 'first.example.test');
        $later = $this->listing($product, 'later.example.test');
        $unselected = $this->listing($product, 'unselected.example.test');
        foreach ([$first, $later, $unselected] as $listing) {
            $listing->update(['availability' => StockStatus::OutOfStock]);
        }
        $first->update(['notify_when_available' => true]);
        $later->update(['notify_when_available' => true]);

        Http::fake([
            $first->url => Http::response($this->offerHtml(379)),
            $later->url => Http::sequence()->push($this->offerHtml(379, availability: 'OutOfStock'))
                ->whenEmpty(Http::response($this->offerHtml(379))),
            $unselected->url => Http::response($this->offerHtml(379)),
        ]);

        $product->updatePrices();
        $user = auth()->user();
        Notification::assertSentToTimes($user, StockAlertNotification::class, 1);
        $firstAlert = Notification::sent($user, StockAlertNotification::class)->sole()->toArray($user);
        $this->assertSame([$first->buy_url], array_column($firstAlert['offers'], 'url'));
        $this->assertNull($unselected->fresh()->availability);

        $product->fresh()->updatePrices();
        $product->fresh()->updatePrices();
        Notification::assertSentToTimes($user, StockAlertNotification::class, 2);
        $nextAlert = Notification::sent($user, StockAlertNotification::class)->last()->toArray($user);
        $this->assertSame([$later->buy_url], array_column($nextAlert['offers'], 'url'));
    }

    public function test_cheaper_offer_mail_is_localized_and_increase_mail_uses_the_correct_direction(): void
    {
        $url = $this->listing($this->product());
        $price = $url->updatePrice(329);
        app()->setLocale('pl');
        $notification = new LowerOfferNotification($url, $price, '379,00 zł', 'Poprzedni sklep');
        $html = (string) $notification->toMail(auth()->user())->render();
        $this->assertStringContainsString('Znaleziono tańszą ofertę', $html);
        $this->assertStringContainsString('Poprzedni sklep', $html);
        $this->assertStringContainsString('379,00 zł', $html);
        $this->assertStringContainsString('Poprzednia najtańsza oferta', json_encode($notification->toDiscord(auth()->user()), JSON_UNESCAPED_UNICODE));

        app()->setLocale('en');
        $increase = new PriceAlertNotification($url, 299, $price);
        $html = (string) $increase->toMail(auth()->user())->render();
        $this->assertStringContainsString('Price increase:', $html);
        $this->assertStringNotContainsString('has had a price reduction', $html);
    }
}
