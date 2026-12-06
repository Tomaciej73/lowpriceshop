<?php

namespace Tests\Feature\Filament;

use App\Enums\ExchangeRateProvider;
use App\Filament\Pages\AppSettingsPage;
use App\Jobs\RegeneratePriceCache;
use App\Jobs\UpdateCurrencyConversionJob;
use App\Models\ExchangeRate;
use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use App\Services\CurrencyConverter;
use App\Services\ExchangeRates\FrankfurterRateSource;
use App\Services\ExchangeRates\YahooFinanceRateSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;
use Tests\Traits\CurrencyConversionTrait;

class AppSettingsCurrencyConversionTest extends TestCase
{
    use CurrencyConversionTrait;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->createQuietly());
        Queue::fake();
    }

    public function test_the_currency_tab_renders_with_conversion_off(): void
    {
        Livewire::test(AppSettingsPage::class)
            ->assertSee('Exchange rates')
            ->assertSee('Base currency')
            ->assertSee('Frankfurter (global reference rates)')
            ->assertSee('National Bank of Poland (tables A and B)')
            ->assertFormSet(['currency_conversion.enabled' => false])
            ->assertFormFieldIsVisible('currency_conversion.provider');
    }

    public function test_enabling_conversion_queues_a_rebuild(): void
    {
        Livewire::test(AppSettingsPage::class)
            ->fillForm([
                'currency_conversion.enabled' => true,
                'currency_conversion.provider' => ExchangeRateProvider::Yahoo->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue(CurrencyConverter::new()->isEnabled());
        $this->assertSame(ExchangeRateProvider::Yahoo, CurrencyConverter::new()->provider());
        Queue::assertPushed(UpdateCurrencyConversionJob::class);
    }

    public function test_disabling_conversion_queues_a_rebuild(): void
    {
        $this->enableCurrencyConversion();

        Livewire::test(AppSettingsPage::class)
            ->fillForm(['currency_conversion.enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(CurrencyConverter::new()->isEnabled());
        Queue::assertPushed(UpdateCurrencyConversionJob::class);
    }

    public function test_saving_unrelated_settings_does_not_queue_a_rebuild(): void
    {
        $this->enableCurrencyConversion();

        Livewire::test(AppSettingsPage::class)
            ->fillForm(['log_retention_days' => 90])
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertNotPushed(UpdateCurrencyConversionJob::class);
    }

    public function test_changing_the_default_currency_queues_a_rebuild_when_converting(): void
    {
        $this->enableCurrencyConversion();

        Livewire::test(AppSettingsPage::class)
            ->fillForm(['default_locale_settings.currency' => 'EUR'])
            ->call('save')
            ->assertHasNoFormErrors();

        Queue::assertPushed(UpdateCurrencyConversionJob::class);
    }

    public function test_manual_rates_are_saved(): void
    {
        $this->enableCurrencyConversion();

        Livewire::test(AppSettingsPage::class)
            ->fillForm([
                'currency_conversion.provider' => ExchangeRateProvider::Manual->value,
                'currency_conversion.manual_rates' => [
                    ['currency' => 'USD', 'rate' => '1.42'],
                ],
            ])
            ->assertFormFieldIsVisible('currency_conversion.manual_rates')
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['USD' => 1.42], CurrencyConverter::new()->manualRates());
    }

    public function test_manual_rates_stop_applying_when_the_default_currency_changes(): void
    {
        $this->enableCurrencyConversion();

        Livewire::test(AppSettingsPage::class)
            ->fillForm([
                'currency_conversion.provider' => ExchangeRateProvider::Manual->value,
                'currency_conversion.manual_rates' => [
                    ['currency' => 'USD', 'rate' => '1.42'],
                    ['currency' => 'GBP', 'rate' => '1.85'],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['GBP' => 1.85, 'USD' => 1.42], CurrencyConverter::new()->manualRates());

        // The rates are CAD per unit. They must not be used as EUR per unit.
        Livewire::test(AppSettingsPage::class)
            ->fillForm(['default_locale_settings.currency' => 'EUR'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['GBP' => 'CAD', 'USD' => 'CAD'], CurrencyConverter::new()->staleManualRates());
        $this->assertSame([], CurrencyConverter::new()->manualRates());

        // Entering only the USD rate again must not bring back the unchanged GBP rate.
        Livewire::test(AppSettingsPage::class)
            ->assertSee('The USD rate was entered for CAD. Enter it again in EUR.')
            ->assertSee('The GBP rate was entered for CAD. Enter it again in EUR.')
            // Replace the saved rows rather than adding to them.
            ->set('data.currency_conversion.manual_rates', [
                'usd' => ['currency' => 'USD', 'rate' => '0.93'],
                'gbp' => ['currency' => 'GBP', 'rate' => '1.85'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['USD' => 0.93], CurrencyConverter::new()->manualRates());
        $this->assertSame(['GBP' => 'CAD'], CurrencyConverter::new()->staleManualRates());

        Livewire::test(AppSettingsPage::class)
            ->set('data.currency_conversion.manual_rates', [
                'usd' => ['currency' => 'USD', 'rate' => '0.93'],
                'gbp' => ['currency' => 'GBP', 'rate' => '1.17'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['GBP' => 1.17, 'USD' => 0.93], CurrencyConverter::new()->manualRates());
        $this->assertSame([], CurrencyConverter::new()->staleManualRates());
    }

    public function test_a_manual_rate_must_be_positive(): void
    {
        $this->enableCurrencyConversion();

        $component = Livewire::test(AppSettingsPage::class)
            ->fillForm([
                'currency_conversion.provider' => ExchangeRateProvider::Manual->value,
                'currency_conversion.manual_rates' => [
                    ['currency' => 'USD', 'rate' => '0'],
                ],
            ])
            ->call('save');

        $this->assertNotEmpty(collect($component->errors()->keys())
            ->filter(fn (string $key): bool => str_ends_with($key, '.rate')));
        $this->assertSame([], CurrencyConverter::new()->manualRates());
    }

    public function test_the_rates_in_use_are_listed(): void
    {
        $this->enableCurrencyConversion();
        Url::factory()->for($this->storeInCurrency('USD'))->create();
        $this->addExchangeRate('2026-11-13', 1.4258);

        Livewire::test(AppSettingsPage::class)
            ->assertSee('1 USD = 1.4258 CAD')
            ->assertSee('2026-11-13');
    }

    public function test_fetch_rates_now_stores_rates_and_rebuilds_caches(): void
    {
        $this->enableCurrencyConversion();
        Url::factory()->for($this->storeInCurrency('USD'))->for(Product::factory()->for(auth()->user()))->create();
        Http::fake([
            FrankfurterRateSource::BASE_URL.'/*' => Http::response(['rates' => [now()->toDateString() => ['CAD' => 1.43]]]),
        ]);

        Livewire::test(AppSettingsPage::class)
            ->call('fetchExchangeRates')
            ->assertNotified('Exchange rates updated');

        $this->assertSame(1, ExchangeRate::query()->count());
        Queue::assertPushed(RegeneratePriceCache::class);
    }

    public function test_fetch_errors_from_the_provider_are_escaped(): void
    {
        $this->enableCurrencyConversion(ExchangeRateProvider::Yahoo);
        Url::factory()->for($this->storeInCurrency('USD'))->create();
        Http::fake([
            YahooFinanceRateSource::BASE_URL.'*' => Http::response(['chart' => ['result' => null, 'error' => ['description' => '<img src=x onerror=alert(1)>']]]),
        ]);

        Livewire::test(AppSettingsPage::class)->call('fetchExchangeRates');

        $notification = collect(session('filament.notifications'))->last();
        $this->assertSame('Some exchange rates could not be fetched', $notification['title']);
        $body = (string) $notification['body'];
        $this->assertStringNotContainsString('<img', $body);
        $this->assertStringContainsString('&lt;img src=x', $body);
    }

    public function test_the_rate_table_explains_foreign_store_currencies_and_distinguishes_checks_from_history(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-03 12:00:00'));
        app()->setLocale('pl');
        $this->enableCurrencyConversion(currency: 'PLN');
        $this->storeInCurrency('INR', 'Sklep indyjski');
        foreach (['2026-11-26', '2026-11-27', '2026-11-30', '2026-12-01', '2026-12-02'] as $date) {
            $this->addExchangeRate($date, 0.043812, base: 'INR', quote: 'PLN');
        }
        Http::fake([FrankfurterRateSource::BASE_URL.'/*' => Http::response(['rates' => ['2026-12-02' => ['PLN' => 0.043812]]])]);
        Livewire::test(AppSettingsPage::class)->call('fetchExchangeRates')
            ->assertSee('1 INR = 0.043812 PLN')->assertSee('Sklep indyjski')
            ->assertSee(__('Rate date'))->assertSee(__('Last checked'))->assertSee(__('Stored daily rates'))
            ->assertSee('2026-12-03 12:00:00')
            ->assertSee(__('Automatic checks: :schedule.', ['schedule' => \App\Services\Helpers\ScheduleHelper::parseCronExpression(config('exchange_rates.refresh_schedule'))]))
            ->assertSee(__('Stored daily rates is the number of dates in the rate history, not the refresh interval. Prices older than the history use the oldest available rate.'));
        $this->assertSame(5, collect(CurrencyConverter::new()->status())->firstWhere('currency', 'INR')['days']);
    }
}
