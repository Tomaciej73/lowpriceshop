<?php

namespace Tests\Feature\Filament;

use App\Console\Commands\FetchExchangeRates;
use App\Dto\PriceCacheDto;
use App\Filament\Pages\CurrencyPreferencesPage;
use App\Filament\Pages\Register;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use App\Notifications\PriceAlertNotification;
use App\Services\CurrencyConverter;
use App\Services\ExchangeRates\FrankfurterRateSource;
use App\Services\Helpers\CurrencyHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Traits\CurrencyConversionTrait;

class CurrencyPreferencesTest extends TestCase
{
    use CurrencyConversionTrait;
    use RefreshDatabase;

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

    private function setAccountRates(): void
    {
        $this->enableCurrencyConversion(currency: 'PLN', enabled: false);
        $this->addExchangeRate(now()->subDay()->toDateString(), 5, 'EUR', 'PLN');
        $this->addExchangeRate(now()->subDay()->toDateString(), 4, 'USD', 'PLN');
    }
}
