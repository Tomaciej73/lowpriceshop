<?php

namespace Tests\Feature\Filament;

use App\Console\Commands\FetchExchangeRates;
use App\Dto\PriceCacheDto;
use App\Enums\ExchangeRateProvider;
use App\Filament\Pages\CurrencyPreferencesPage;
use App\Filament\Pages\Register;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Widgets\PriceHistoryChart;
use App\Filament\Resources\ProductResource\Widgets\PriceHistoryTable;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Jobs\SyncMissingExchangeRate;
use App\Models\Price;
use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use App\Notifications\PriceAlertNotification;
use App\Services\CurrencyConverter;
use App\Services\ExchangeRates\FrankfurterRateSource;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\LocaleHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Number;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Traits\CurrencyConversionTrait;

class CurrencyPreferencesTest extends TestCase
{
    use CurrencyConversionTrait;
    use RefreshDatabase;

    public function test_currency_options_offer_current_codes_and_keep_saved_legacy_values(): void
    {
        $options = LocaleHelper::getAllCurrencyLocalesAsOptions();
        $this->assertArrayHasKey('VND', $options);
        $this->assertArrayHasKey('RUB', $options);
        $this->assertArrayNotHasKey('ADP', $options);
        $this->assertStringContainsString('Historical currency', LocaleHelper::getAllCurrencyLocalesAsOptions(['ADP'])['ADP']);
    }

    public function test_registration_sets_the_new_account_currencies(): void
    {
        Mail::fake();
        Queue::fake();

        Livewire::test(Register::class)->fillForm([
            'name' => 'Currency tester',
            'email' => 'currency-tester@example.test',
            'password' => 'Test-password-2026!',
            'passwordConfirmation' => 'Test-password-2026!',
        ])->call('register')->assertHasNoFormErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'currency-tester@example.test',
            'primary_currency' => 'EUR',
            'secondary_currency' => 'USD',
        ]);
    }

    public function test_each_account_can_save_its_own_distinct_currencies_and_choose_a_single_currency(): void
    {
        Queue::fake([SyncMissingExchangeRate::class]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user);

        $form = Livewire::test(CurrencyPreferencesPage::class)
            ->assertSet('data.primary_currency', 'EUR')
            ->assertSet('data.secondary_currency', 'USD')
            ->fillForm(['primary_currency' => 'GBP', 'secondary_currency' => 'GBP'])
            ->call('save')->assertHasFormErrors(['secondary_currency' => 'different']);

        $form->fillForm(['primary_currency' => 'GBP', 'secondary_currency' => 'PLN'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('GBP', $user->fresh()->primary_currency);
        $this->assertSame('PLN', $user->fresh()->secondary_currency);
        $this->assertSame('EUR', $other->fresh()->primary_currency);
        $this->assertSame('USD', $other->fresh()->secondary_currency);

        $form->fillForm(['secondary_currency' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($user->fresh()->secondary_currency);
    }

    public function test_offer_prices_use_saved_rates_and_keep_the_store_price_when_rates_are_missing(): void
    {
        $this->setAccountRates();
        $user = User::factory()->create(['ui_locale' => 'en']);
        $converter = CurrencyConverter::new();
        $olderReading = now()->subDay();
        $this->addExchangeRate(now()->toDateString(), 4.5, 'EUR', 'PLN');

        $older = $converter->offerPrice(250, 'PLN', 'pl_PL', $olderReading, $user);
        $this->assertSame('€50.00 ($62.50)', $older->text());
        $this->assertStringContainsString('250,00', $older->hint);
        $this->assertSame('€55.56 ($62.50)', $converter->offerPrice(250, 'PLN', 'pl_PL', now(), $user)->text());

        $this->assertSame(
            CurrencyHelper::toString(250, locale: 'de_CH', iso: 'CHF'),
            $converter->offerPrice(250, 'CHF', 'de_CH', $olderReading, $user)->text(),
        );
        $user->forceFill(['primary_currency' => 'CHF', 'secondary_currency' => 'PLN']);
        $this->assertSame(
            CurrencyHelper::toString(250, locale: 'pl_PL', iso: 'PLN'),
            $converter->offerPrice(250, 'PLN', 'pl_PL', $olderReading, $user)->text(),
        );

        // A legacy cache can already contain an amount converted into the app currency.
        $cached = PriceCacheDto::fromArray([
            'price' => 500, 'unit_price' => 500, 'currency' => 'PLN', 'locale' => 'pl_PL',
            'original_price' => 125, 'original_unit_price' => 125, 'original_currency' => 'USD',
            'original_locale' => 'en_US', 'exchange_rate' => 4, 'last_scrape' => $olderReading->toDateTimeString(),
        ]);
        $user->forceFill(['primary_currency' => 'EUR', 'secondary_currency' => 'USD']);
        $this->assertSame('€100.00 ($125.00)', $cached->displayPrice($user)->text());

        $user->forceFill(['primary_currency' => 'RUB', 'secondary_currency' => 'USD']);
        $fallback = $converter->offerPrice(250, 'PLN', 'pl_PL', $olderReading, $user);
        $this->assertSame('$62.50', $fallback->text());
        $this->assertSame('USD', $fallback->currency);
        $this->assertStringContainsString('No exchange rate for PLN to RUB', $fallback->hint);
    }

    public function test_saving_a_new_currency_fetches_only_the_missing_rate_in_the_queue(): void
    {
        $this->setAccountRates();
        $this->actingAs(User::factory()->create());
        Queue::fake([SyncMissingExchangeRate::class]);
        Http::preventStrayRequests();

        Livewire::test(CurrencyPreferencesPage::class)
            ->fillForm(['primary_currency' => 'GBP'])
            ->assertSeeText('No saved GBP rate from Frankfurter')
            ->call('save')->assertHasNoFormErrors();

        Queue::assertPushed(SyncMissingExchangeRate::class, 1);
        Queue::assertPushed(SyncMissingExchangeRate::class, fn (SyncMissingExchangeRate $job): bool => $job->currency === 'GBP' && $job->base === 'PLN');
        Http::fake([FrankfurterRateSource::BASE_URL.'/*' => Http::response(['rates' => [now()->toDateString() => ['PLN' => 6.0]]])]);
        (new SyncMissingExchangeRate('GBP', 'PLN', ExchangeRateProvider::Frankfurter))->handle(CurrencyConverter::new());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['base'] === 'GBP' && $request['symbols'] === 'PLN');
        $this->assertSame(6.0, CurrencyConverter::new()->rate('GBP'));
    }

    public function test_a_new_store_currency_rate_rebuilds_its_comparison_cache_from_saved_prices(): void
    {
        $this->enableCurrencyConversion(currency: 'PLN');
        $store = $this->storeInCurrency('GBP');
        $url = Url::factory()->for($store)->withPrices([100])->create();
        $this->assertSame('GBP', $url->product->fresh()->getPriceCache()->sole()->getCurrency());

        Http::fake([FrankfurterRateSource::BASE_URL.'/*' => Http::response(['rates' => [now()->subDay()->toDateString() => ['PLN' => 6.0]]])]);
        (new SyncMissingExchangeRate('GBP', 'PLN', ExchangeRateProvider::Frankfurter))->handle(CurrencyConverter::new());

        $price = $url->product->fresh()->getPriceCache()->sole();
        $this->assertSame('PLN', $price->getCurrency());
        $this->assertSame(600.0, $price->getPrice());
        $this->assertSame(100.0, (float) $url->prices()->sole()->price);
        Http::assertSentCount(1);
    }

    public function test_changing_currencies_updates_the_same_saved_offers_and_their_history(): void
    {
        $this->setAccountRates();
        $this->addExchangeRate(now()->subDay()->toDateString(), 6, 'GBP', 'PLN');
        $owner = User::factory()->create(['ui_locale' => 'en']);
        $this->actingAs($owner);
        $product = Product::factory()->for($owner)->create(['notify_price' => 200]);
        $store = $this->storeInCurrency('PLN');
        $offer = Url::factory()->for($product)->for($store)->withPrices([300])->create();

        Livewire::test(PriceHistoryTable::class, ['record' => $product])->assertSeeText('€60.00 ($75.00)');
        Livewire::test(CurrencyPreferencesPage::class)->fillForm(['primary_currency' => 'GBP'])->call('save')->assertHasNoFormErrors();
        $owner->refresh();
        Livewire::test(PriceHistoryTable::class, ['record' => $product])->assertSeeText('£50.00 ($75.00)');
        Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()])->assertSeeText('£50.00')->assertSeeText('($75.00)');

        $widget = Livewire::test(PriceHistoryChart::class, ['record' => $product])->instance();
        $chart = (fn (): array => $this->getData())->call($widget);
        $this->assertSame(['GBP'], $chart['currencies']);
        $this->assertEquals([50.0], collect($chart['datasets'][0]['data'])->values()->all());
        $this->assertSame(300.0, (float) $offer->prices()->sole()->price);
    }

    public function test_product_edit_keeps_existing_amounts_and_saves_new_range_in_the_selected_currency(): void
    {
        $this->setAccountRates();
        $user = User::factory()->create();
        $this->actingAs($user);
        $product = Product::factory()->for($user)->create([
            'notify_price' => 250.01, 'ignore_price_below' => 50.0, 'ignore_price_above' => 500.0,
        ]);

        $form = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.notify_price_currency', 'PLN')
            ->assertSet('data.notify_price', 250.01)
            ->assertSet('data.price_range_currency', 'PLN')
            ->assertSet('data.ignore_price_below', 50.0)
            ->assertSet('data.ignore_price_above', 500.0);
        $form->fillForm(['price_range_currency' => 'EUR', 'ignore_price_below' => 20, 'ignore_price_above' => 80])
            ->call('save')->assertHasNoFormErrors();

        $product->refresh();
        $this->assertEqualsWithDelta(250.01, (float) $product->notify_price, 0.0001);
        $this->assertSame('PLN', $product->notify_price_currency);
        $this->assertSame('EUR', $product->price_range_currency);
        $this->assertSame(20.0, $product->ignore_price_below);
        $this->assertSame(80.0, $product->ignore_price_above);
        $this->assertNotNull($product->priceOutsideRange(19, 'EUR'));
        $this->assertNull($product->priceOutsideRange(21, 'EUR'));
        $this->assertNull($product->priceOutsideRange(100, 'RUB'));
    }

    public function test_a_usd_target_uses_the_offer_dates_rate_and_survives_base_and_preference_changes(): void
    {
        Http::preventStrayRequests();
        $this->enableCurrencyConversion(currency: 'PLN');
        $this->addExchangeRate(now()->subDay()->toDateString(), 5, 'USD', 'PLN');
        $this->addExchangeRate(now()->toDateString(), 4, 'USD', 'PLN');
        $this->addExchangeRate(now()->toDateString(), 0.181818, 'CZK', 'PLN');
        $owner = User::factory()->create(['primary_currency' => 'USD', 'secondary_currency' => null]);
        $this->actingAs($owner);
        $product = Product::factory()->for($owner)->create(['notify_price' => null]);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.notify_price_currency', 'USD')
            ->fillForm(['notify_price' => 100])->call('save')->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame(100.0, (float) $product->notify_price);
        $this->assertSame('USD', $product->notify_price_currency);
        $offer = (new Price)->forceFill(['price' => 430, 'created_at' => now()->subDay()]);
        $this->assertTrue($product->shouldNotifyOnPrice($offer, 'PLN'));
        $offer->created_at = now();
        $this->assertFalse($product->shouldNotifyOnPrice($offer, 'PLN'));

        Livewire::test(CurrencyPreferencesPage::class)->fillForm(['primary_currency' => 'CZK'])->call('save')->assertHasNoFormErrors();
        $this->enableCurrencyConversion(currency: 'CZK');
        $this->addExchangeRate(now()->toDateString(), 5.5, 'PLN', 'CZK');
        $this->addExchangeRate(now()->toDateString(), 22, 'USD', 'CZK');

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.notify_price', 100)
            ->assertSet('data.notify_price_currency', 'USD');
        $this->assertFalse($product->shouldNotifyOnPrice($offer, 'PLN'));
        $offer->price = 400;
        $this->assertTrue($product->shouldNotifyOnPrice($offer, 'PLN'));
        $this->assertContains('USD', CurrencyConverter::new()->neededCurrencies());
        $offer->price = 101;
        $this->assertFalse($product->shouldNotifyOnPrice($offer, 'USD'));
    }

    public function test_account_currencies_are_included_in_the_scheduled_sync_even_without_app_conversion(): void
    {
        $this->enableCurrencyConversion(currency: 'PLN', enabled: false);
        User::factory()->create(['primary_currency' => 'GBP', 'secondary_currency' => 'USD']);
        Http::fake([
            FrankfurterRateSource::BASE_URL.'/*' => fn (Request $request) => Http::response([
                'base' => $request['base'],
                'rates' => [now()->toDateString() => ['PLN' => 5.0]],
            ]),
        ]);

        $this->artisan(FetchExchangeRates::COMMAND)->assertSuccessful();

        $this->assertSame(['GBP', 'USD'], CurrencyConverter::new()->neededCurrencies());
        $this->assertSame(5.0, CurrencyConverter::new()->rate('GBP'));
        $this->assertSame(5.0, CurrencyConverter::new()->rate('USD'));
        Http::assertSentCount(2);
    }

    public function test_product_offer_amounts_and_alerts_use_the_owners_preferences(): void
    {
        $this->setAccountRates();
        $owner = User::factory()->create(['ui_locale' => 'en']);
        $this->actingAs($owner);

        $product = Product::factory()->create(['user_id' => $owner->id]);
        $store = $this->storeInCurrency('PLN', locale: 'pl_PL');
        $url = Url::factory()->withPrices([250])->create(['product_id' => $product->id, 'store_id' => $store->id]);
        $product->urls()->create([
            'url' => 'https://watched.example.test/p/offer',
            'pending_offer_quote' => ['price' => 100, 'currency' => 'USD', 'checked_at' => now()->toIso8601String()],
        ]);

        Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()])
            ->assertSeeText('€50.00')->assertSeeText('($62.50)')
            ->assertSeeText('€80.00')->assertSeeText('($100.00)');
        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()->assertSeeText('€50.00')->assertSeeText('($62.50)');

        $other = User::factory()->create(['primary_currency' => 'PLN', 'secondary_currency' => null]);
        $this->actingAs($other);
        $price = $url->latestPrice()->firstOrFail();
        $alert = new PriceAlertNotification($url, price: $price);
        $this->assertSame('€50.00 ($62.50)', $alert->toArray($owner)['newPrice']);
        $this->assertStringContainsString('€50.00 ($62.50)', $alert->toMail($owner)->subject);
        $this->assertSame(250.0, (float) $price->price);
    }

    public function test_changing_account_currency_displays_the_saved_target_equivalent_in_the_panel_and_alerts(): void
    {
        $this->travelTo(now()->subDay()->startOfDay());
        Http::preventStrayRequests();
        Notification::fake();
        $this->enableCurrencyConversion(currency: 'PLN', enabled: false);
        $this->addExchangeRate(now()->toDateString(), 4.05, 'USD', 'PLN');
        $this->addExchangeRate(now()->toDateString(), 1.5, 'GEL', 'PLN');
        $this->addExchangeRate(now()->addDay()->toDateString(), 1.35, 'GEL', 'PLN');

        $owner = User::factory()->create(['primary_currency' => 'USD', 'secondary_currency' => null, 'ui_locale' => 'en']);
        $this->actingAs($owner);
        $product = Product::factory()->for($owner)->create([
            'title' => 'Laptop', 'notify_price' => 90, 'notify_price_currency' => 'USD',
            'notify_percent' => null, 'notify_on_change' => false,
        ]);
        $url = Url::factory()->for($product)->for($this->storeInCurrency('USD'))->create();
        $url->updatePrice(100);

        Livewire::test(CurrencyPreferencesPage::class)->fillForm(['primary_currency' => 'GEL', 'secondary_currency' => 'USD'])
            ->call('save')->assertHasNoFormErrors();
        $owner->refresh();

        $convertedTarget = Number::currency(243, in: 'GEL', locale: 'en');
        $target = '≈ '.$convertedTarget.' (saved as $90.00)';
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.notify_price_currency', 'USD')
            ->assertSet('data.notify_price', 90)
            ->assertSeeText($target);
        $this->get(ProductResource::getUrl('view', ['record' => $product]))->assertOk()
            ->assertSeeText(Number::currency(270, in: 'GEL', locale: 'en'))
            ->assertSeeText($target);

        $this->travel(1)->minutes();
        $url->updatePrice(95);
        Notification::assertNothingSent();

        $this->travel(1)->minutes();
        $url->updatePrice(90);
        $alert = Notification::sent($owner, PriceAlertNotification::class)->sole();
        $this->travel(1)->days();

        $this->assertSame($convertedTarget.' ($90.00)', $alert->toArray($owner)['newPrice']);
        $this->assertSame($target, $alert->toArray($owner)['targetPrice']);
        $this->assertStringContainsString('Target price '.$target, (string) $alert->toMail($owner)->render());
        $this->assertStringContainsString('Target price '.$target, $alert->toDatabase($owner)['body']);
        $this->assertSame($target, array_column($alert->toDiscord($owner)->fields, 'value', 'name')['Your target price']);
        $this->assertSame(90.0, (float) $product->fresh()->notify_price);
        $this->assertSame('USD', $product->fresh()->notify_price_currency);
    }

    private function setAccountRates(): void
    {
        $this->enableCurrencyConversion(currency: 'PLN', enabled: false);
        $this->addExchangeRate(now()->subDay()->toDateString(), 5, 'EUR', 'PLN');
        $this->addExchangeRate(now()->subDay()->toDateString(), 4, 'USD', 'PLN');
    }
}
