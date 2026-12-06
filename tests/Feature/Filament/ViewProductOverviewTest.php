<?php

namespace Tests\Feature\Filament;

use App\Dto\ProductCardDto;
use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\Insights\ProductInsights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;
use Tests\Traits\CurrencyConversionTrait;

class ViewProductOverviewTest extends TestCase
{
    use CurrencyConversionTrait;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private function product(): Product
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [120.0, 100.0])
            ->create(['user_id' => $this->user->id]);

        return $this->withVerdict($product, 'good');
    }

    /**
     * Set the deal-score verdict. Keep the rest of the insights cache: the
     * Insights tab renders from it.
     */
    private function withVerdict(Product $product, string $verdictKey): Product
    {
        $insights = $product->insights_cache ?? [];
        $insights['dealScore'] = [
            'score' => $verdictKey === 'wait' ? 1.0 : 8.0, 'verdictKey' => $verdictKey, 'verdict' => ucfirst($verdictKey),
            'isAllTimeLow' => false, 'lowConfidence' => false,
        ];
        $product->forceFill(['insights_cache' => $insights])->saveQuietly();

        return $product->fresh();
    }

    private function twoListings(): Product
    {
        return Product::factory()
            ->addUrlWithPrices('https://example.com/cheap', [60.0, 50.0])
            ->addUrlWithPrices('https://example.org/dear', [80.0, 70.0])
            ->create(['user_id' => $this->user->id]);
    }

    public function test_overview_shows_the_verdict_panel_with_a_buy_button(): void
    {
        $product = $this->product();
        $store = $product->getPriceCache()->first()->getStoreName();

        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()
            ->assertSee('pb-verdict', false)
            ->assertSee('Good price')
            ->assertSee('Buy now at '.$store)
            ->assertSee('pb-btn-neutral pb-btn-buy', false)
            ->assertSee('href="https://example.com/item"', false)
            ->assertSee('product-price-summary', false);
    }

    public function test_meter_summary_states_the_distance_from_the_average(): void
    {
        $this->assertSame('41% below average', ProductCardDto::meterSummary(21, 35.67));
        $this->assertSame('74% above average', ProductCardDto::meterSummary(62, 35.67));
        $this->assertSame('About average', ProductCardDto::meterSummary(35, 35.67));
        $this->assertNull(ProductCardDto::meterSummary(10, 0));
    }

    public function test_meter_colours_only_the_dot(): void
    {
        $this->get(ProductResource::getUrl('view', ['record' => $this->product()]))
            ->assertOk()
            ->assertSee('pb-meter__dot pb-meter__dot--good', false);
    }

    /**
     * The panel gives the same reason for the verdict as the dashboard card,
     * so the page and the card never disagree.
     */
    public function test_the_panel_gives_the_card_verdict_reason(): void
    {
        $product = $this->product();
        $reason = ProductCardDto::fromProduct($product)->verdictReason;

        $this->assertNotNull($reason);

        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()
            ->assertSeeInOrder(['pb-verdict__label', $reason], false)
            ->assertDontSee('of days in the last 12 months')
            ->assertDontSee('of the days we tracked')
            ->assertDontSee('pb-meter__summary', false);
    }

    /**
     * Buy is the filled brand button only when the product is good to buy.
     */
    public function test_buy_is_neutral_when_the_verdict_says_wait(): void
    {
        $product = $this->withVerdict(Product::factory()
            ->addUrlWithPrices('https://example.com/item', [100.0, 120.0])
            ->create(['user_id' => $this->user->id]), 'wait');

        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()
            ->assertSee('Consider waiting')
            ->assertDontSee('pb-btn-buy', false);
    }

    public function test_one_price_shows_words_in_place_of_the_meter(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [124.0])
            ->create(['user_id' => $this->user->id]);

        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('Always $124.00 so far')
            ->assertDontSee('pb-meter__dot', false);
    }

    /**
     * The 12-month low tile flags a low that the meter leaves out, so the
     * tile and the meter do not show two different lows without a word.
     */
    public function test_an_unusual_low_is_flagged_on_the_tile_and_under_the_meter(): void
    {
        $prices = array_map(fn (int $day): float => 98.0 + ($day % 7), range(1, 30));
        array_splice($prices, 10, 0, [40.0]);
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', $prices)
            ->create(['user_id' => $this->user->id]);

        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('1 unusual price left out of the range')
            ->assertSeeInOrder(['12-month low', '$40.00', 'Unusual reading, left out of the meter'])
            ->assertSee('pb-tile__note--warn', false);
    }

    public function test_tabs_have_tab_semantics_and_restore_the_selected_section(): void
    {
        $product = $this->product();

        Livewire::test(\App\Filament\Resources\ProductResource\Pages\ViewProduct::class, ['record' => $product->id])
            ->set('productTab', 'insights');

        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()
            ->assertSee('aria-controls="pb-tab-overview"', false)
            ->assertSee('role="tabpanel"', false)
            ->assertSee("x-bind:aria-selected=\"tab === 'overview' ? 'true' : 'false'\"", false);

        Livewire::test(\App\Filament\Resources\ProductResource\Pages\ViewProduct::class, ['record' => $product->id])
            ->assertSet('productTab', 'insights');
    }

    /**
     * On a phone the header actions sit in a bar at the bottom of the screen.
     * The thumb zone goes to Buy, and the admin actions go in a menu.
     */
    public function test_the_phone_action_bar_leads_with_buy(): void
    {
        $html = $this->get(ProductResource::getUrl('view', ['record' => $this->product()]))->getContent();

        $this->assertMatchesRegularExpression('/href="https:\/\/example\.com\/item"[^>]*pb-phone-only|pb-phone-only[^>]*href="https:\/\/example\.com\/item"/s', $html);
        $this->assertStringContainsString('pb-phone-only pb-phone-menu', $html);
        $this->assertSame(3, substr_count($html, 'pb-desktop-only'));
    }

    public function test_overview_and_insights_name_the_same_store_when_prices_tie(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/a', [60.0, 50.0])
            ->addUrlWithPrices('https://example.org/b', [70.0, 50.0])
            ->create(['user_id' => $this->user->id])
            ->fresh();

        $this->assertSame(
            ProductCardDto::fromProduct($product)->latestPrice?->getStoreName(),
            ProductInsights::build($product)->bestStore,
        );
        $this->assertSame($product->urls()->orderBy('id')->first()->id, $product->getPriceCache()->first()->getUrlId());
    }

    public function test_overview_tabs_are_overview_insights_and_price_history(): void
    {
        $this->get(ProductResource::getUrl('view', ['record' => $this->product()]))
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Insights', 'Price history']);
    }

    public function test_where_to_buy_lists_each_listing_with_actions(): void
    {
        $product = $this->product();

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSee('Where to buy')
            ->assertSeeHtml('href="https://example.com/item"')
            ->assertSeeHtml("mountAction('edit'")
            ->assertSeeHtml("mountAction('fetch'")
            ->assertSeeHtml("mountAction('delete'")
            ->assertSeeHtml('pb-where__menu');
    }

    public function test_blocked_offer_shows_an_unconfirmed_price_and_the_reason_for_the_failed_check(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);
        $offer = $product->urls()->create([
            'url' => 'https://store.example.test/p/shoes',
            'variant' => ['values' => ['42']],
            'last_checked_at' => now(),
            'last_check_failed' => true,
            'last_check_reason' => CheckFailureReason::AccessDenied,
        ]);

        $response = $this->get(ProductResource::getUrl('view', ['record' => $product]));
        $response->assertOk()
            ->assertSeeText('1 offer without a price history')
            ->assertSeeText('Price not confirmed')
            ->assertDontSeeText('0 listings at 0 stores');

        $overview = (new Crawler($response->getContent()))->filter('.pb-verdict');
        $this->assertStringNotContainsString('Best price at', $overview->text());
        $this->assertStringNotContainsString('Unavailable', $overview->text());

        $widget = Livewire::test(ProductUrlStats::class, ['record' => $product]);
        $widget->assertSeeText('Waiting for the first price')->assertSeeText('Store denied access');
        $row = (new Crawler($widget->html()))->filter('.pb-where__table tbody > tr');
        $this->assertSame('-', $row->filter('.pb-where__c-unit')->text());
        $this->assertSame($offer->url, $row->filter('.pb-where__actions a')->attr('href'));
    }

    public function test_where_to_buy_keeps_unavailable_offers_in_the_table_and_describes_their_alerts(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://available.example.test/offer', [124, 120])
            ->addUrlWithPrices('https://sold-out.example.test/offer', [110, 100], availability: StockStatus::OutOfStock)
            ->create(['user_id' => $this->user->id]);
        $pending = $product->urls()->create([
            'url' => 'https://watched.example.test/offer',
            'availability' => StockStatus::OutOfStock,
            'notify_when_available' => true,
            'pending_offer_quote' => ['price' => 90.50, 'currency' => 'USD', 'checked_at' => now()->toIso8601String()],
        ]);

        $widget = Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()]);
        $dom = new Crawler($widget->html());
        $table = $dom->filter('.pb-where__table');
        $rows = $table->filter('tbody > tr');

        $this->assertCount(1, $table);
        $this->assertCount(3, $rows);
        foreach ($rows as $node) {
            $this->assertCount($table->filter('thead th')->count(), (new Crawler($node))->filter('td'));
        }
        $this->assertSame('https://available.example.test/offer', $rows->eq(0)->filter('.pb-where__actions a')->attr('href'));
        $this->assertStringContainsString('Notify when available', $rows->eq(1)->text());
        $pausedAlert = $rows->eq(1)->filter('[tabindex="0"][x-tooltip]');
        $this->assertStringContainsString('Enable the availability alert', $pausedAlert->attr('x-tooltip'));
        $watched = $rows->eq(2);
        $this->assertSame($pending->url, $watched->filter('.pb-where__actions a')->attr('href'));
        $this->assertSame('$90.50', $watched->filter('.pb-where__c-unit')->text());
        $activeAlert = $watched->filter('.pb-pill[tabindex="0"][x-tooltip]');
        $hint = 'We will notify you when this offer is back in stock.';
        $this->assertSame('Out of stock', $activeAlert->text());
        $this->assertStringContainsString($hint, $activeAlert->attr('x-tooltip'));
        $this->assertSame($hint, $dom->filter('#'.$activeAlert->attr('aria-describedby'))->text());
    }

    public function test_where_to_buy_shows_foreign_pack_and_unit_prices_before_the_pln_equivalent(): void
    {
        $this->user->forceFill(['primary_currency' => null, 'secondary_currency' => null])->save();
        $this->enableCurrencyConversion(currency: 'PLN');
        SettingsHelper::setSetting('default_locale_settings', ['locale' => 'pl_PL', 'currency' => 'PLN']);
        $quoteDate = now()->subDay();
        $this->addExchangeRate($quoteDate->toDateString(), 4.03252, quote: 'PLN');
        $this->addExchangeRate(now()->toDateString(), 4.25, quote: 'PLN');

        $product = Product::factory()->create(['user_id' => $this->user->id]);
        Url::factory()->withPrices([246])->create([
            'url' => 'https://store.example.test/p/two-pack',
            'product_id' => $product->id,
            'store_id' => $this->storeInCurrency('USD')->id,
            'price_factor' => 2,
        ]);
        $product->urls()->create([
            'url' => 'https://watched.example.test/p/offer',
            'availability' => StockStatus::OutOfStock,
            'pending_offer_quote' => ['price' => 100, 'currency' => 'USD', 'checked_at' => $quoteDate->toIso8601String()],
        ]);
        $product->urls()->create([
            'url' => 'https://no-rate.example.test/p/offer',
            'availability' => StockStatus::OutOfStock,
            'pending_offer_quote' => ['price' => 100, 'currency' => 'CHF', 'checked_at' => $quoteDate->toIso8601String()],
        ]);

        $widget = Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()]);
        $rows = (new Crawler($widget->html()))->filter('.pb-where__table tbody > tr');
        $pln = fn (float $price): string => CurrencyHelper::toString($price, iso: 'PLN');

        $this->assertSame('$123.00 ('.$pln(496).')', $rows->eq(0)->filter('.pb-where__c-unit')->text());
        $this->assertSame('$246.00 ('.$pln(992).')', $rows->eq(0)->filter('.pb-where__c-pack')->text());
        $this->assertSame(CurrencyHelper::toString(100, iso: 'USD').' ('.$pln(403.25).')', $rows->eq(1)->filter('.pb-where__c-unit')->text());
        $this->assertSame(CurrencyHelper::toString(100, iso: 'CHF'), $rows->eq(2)->filter('.pb-where__c-unit')->text());

        $overview = $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('('.$pln(496).')');
        $this->assertSame('$123.00', (new Crawler($overview->getContent()))->filter('.pb-verdict__price')->text());
    }

    public function test_the_edit_listing_modal_saves_with_a_save_button(): void
    {
        $product = $this->product();

        $widget = Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->mountAction('edit', ['url' => $product->urls()->first()->id])
            ->instance();

        $this->assertSame('Save', $widget->getMountedAction()->getModalSubmitAction()->getLabel());
    }

    public function test_where_to_buy_marks_the_best_value_listing_and_labels_the_mobile_cells(): void
    {
        $product = $this->withVerdict($this->twoListings(), 'good');

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSeeInOrder(['Best value', 'https://example.com/cheap', 'https://example.org/dear'])
            ->assertSeeHtml('pb-btn-buy')
            ->assertSeeHtml('class="is-best"')
            ->assertSeeHtml('pb-where__c-delta" data-label="30 days"');
    }

    /**
     * Mint and the filled Buy mean a good price. When the verdict is not good,
     * the cheapest row is only the cheapest.
     */
    public function test_where_to_buy_marks_only_the_cheapest_when_not_good_to_buy(): void
    {
        $product = $this->withVerdict($this->twoListings(), 'wait');

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSee('Cheapest here')
            ->assertDontSee('Best value')
            ->assertDontSeeHtml('pb-btn-buy')
            ->assertDontSeeHtml('class="is-best"');
    }

    public function test_where_to_buy_does_not_mark_a_single_listing(): void
    {
        Livewire::test(ProductUrlStats::class, ['record' => $this->product()])
            ->assertDontSee('Best value');
    }

    /**
     * Without currency conversion the page cannot rank listings or give a
     * verdict, so it says so and shows each row's currency.
     */
    public function test_mixed_currencies_explain_the_missing_verdict_and_show_the_currency(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);

        foreach (['ZAR' => 'en_ZA', 'USD' => 'en_US'] as $currency => $locale) {
            $store = Store::factory()->create([
                'settings' => ['locale_settings' => ['locale' => $locale, 'currency' => $currency]],
            ]);
            Url::factory()->withPrices([100, 200])->createOne([
                'product_id' => $product->id,
                'store_id' => $store->id,
            ]);
        }
        $product = $product->fresh();

        $this->get(ProductResource::getUrl('view', ['record' => $product]))
            ->assertOk()
            ->assertSee('No verdict: mixed currencies');

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSeeHtml('pb-where__currency">ZAR')
            ->assertSeeHtml('pb-where__currency">USD')
            ->assertDontSee('Best value')
            ->assertDontSee('Cheapest here');
    }

    /**
     * An out-of-stock listing in another currency does not block the verdict.
     * Its prices stay out of the numbers, and its row shows its currency.
     */
    public function test_an_out_of_stock_listing_in_another_currency_keeps_the_verdict(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);
        $rows = [
            ['USD', 'en_US', [120, 100], null],
            ['USD', 'en_US', [130, 110], null],
            ['ZAR', 'en_ZA', [9000, 9500], StockStatus::OutOfStock->value],
        ];

        foreach ($rows as [$currency, $locale, $prices, $availability]) {
            $store = Store::factory()->create([
                'settings' => ['locale_settings' => ['locale' => $locale, 'currency' => $currency]],
            ]);
            Url::factory()->withPrices($prices)->createOne([
                'product_id' => $product->id,
                'store_id' => $store->id,
                'availability' => $availability,
            ]);
        }
        $product = $product->fresh();
        $product->updatePriceCache();
        $product->updateInsightsCache();
        $product = $product->fresh();

        $this->assertLessThan(1000, ProductInsights::for($product)->stats->highest);
        $this->assertNotSame('No verdict: mixed currencies', ProductCardDto::fromProduct($product)->verdictReason);

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSeeHtml('pb-where__currency">ZAR')
            ->assertDontSee('not ranked');
    }

    public function test_a_page_without_a_comparison_does_not_name_a_best_price(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);

        foreach (['ZAR' => 'en_ZA', 'USD' => 'en_US'] as $currency => $locale) {
            $store = Store::factory()->create([
                'settings' => ['locale_settings' => ['locale' => $locale, 'currency' => $currency]],
            ]);
            Url::factory()->withPrices([100, 200])->createOne(['product_id' => $product->id, 'store_id' => $store->id]);
        }

        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('Compare the stores below')
            ->assertDontSee('Best price at');
    }

    public function test_the_target_tile_names_the_listing_that_reached_it(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/pack', [60.0, 52.0], 7)
            ->create(['user_id' => $this->user->id, 'notify_price' => 65]);
        $store = $product->fresh()->getPriceCache()->first()->getStoreName();

        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('Reached at '.$store.' ($52.00 pack)');
    }

    /**
     * Today's price can be a bad reading too. The verdict stays, with a note.
     */
    public function test_an_unusual_price_today_gets_a_check_note(): void
    {
        $prices = array_merge(array_fill(0, 30, 100.0), [20.0]);
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', $prices)
            ->create(['user_id' => $this->user->id]);

        $this->get(ProductResource::getUrl('view', ['record' => $product->fresh()]))
            ->assertOk()
            ->assertSee('Unusually low. Check the store page before you buy.');
    }

    public function test_the_delete_listing_confirmation_names_the_store_and_the_history(): void
    {
        $product = $this->product();
        $url = $product->urls()->first();
        $store = $product->getPriceCache()->first()->getStoreName();

        $action = Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->mountAction('delete', ['url' => $url->id])
            ->instance()
            ->getMountedAction();

        $this->assertSame('danger', $action->getColor());
        $this->assertSame('Delete the '.$store.' listing?', $action->getModalHeading());
        $this->assertSame('Its 2 recorded prices are deleted too.', $action->getModalDescription());
        $this->assertSame('Delete listing', $action->getModalSubmitAction()->getLabel());
    }

    public function test_deleting_a_listing_says_listing_deleted(): void
    {
        $product = $this->product();

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->callAction('delete', arguments: ['url' => $product->urls()->first()->id])
            ->assertNotified('Listing deleted');

        $this->assertSame(0, $product->urls()->count());
    }

    public function test_the_row_menu_trigger_announces_its_menu(): void
    {
        Livewire::test(ProductUrlStats::class, ['record' => $this->product()])
            ->assertSeeHtml('aria-haspopup="menu"')
            ->assertSeeHtml('pb-where__menu-trigger');
    }

    /**
     * On a phone the bottom bar holds Buy, so the panel Buy is hidden there.
     */
    public function test_the_panel_buy_is_hidden_on_phones(): void
    {
        $this->get(ProductResource::getUrl('view', ['record' => $this->product()]))
            ->assertOk()
            ->assertSee('pb-verdict__buy-link', false);
    }

    /**
     * The table shows pack prices when any listing is a pack, also when the
     * cheapest listing is a single item.
     */
    public function test_where_to_buy_shows_pack_prices_when_any_listing_is_a_pack(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/single', [10, 10])
            ->addUrlWithPrices('https://example.org/six-pack', [72, 72], 6)
            ->create(['user_id' => $this->user->id]);

        Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()])
            ->assertSee('Pack price')
            ->assertSee('$72.00');
    }

    /**
     * An out-of-stock pack shows its pack price as well as its unit price.
     */
    public function test_an_out_of_stock_pack_shows_its_pack_price(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/single', [10, 10])
            ->addUrlWithPrices('https://example.org/six-pack', [72, 66], 6, StockStatus::OutOfStock)
            ->create(['user_id' => $this->user->id]);

        Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()])
            ->assertSee('$11.00')
            ->assertSee('$66.00');
    }

    /**
     * Legacy query parameters cannot override private navigation state or
     * bind a search phrase to the browser's URL.
     */
    public function test_product_sections_ignore_legacy_search_parameters(): void
    {
        $product = Product::factory()->create(['user_id' => auth()->id()]);

        $this->get(ProductResource::getUrl('view', ['record' => $product]).'?tab=insights&searchQuery=private')
            ->assertOk()
            ->assertSee('productTab', false)
            ->assertDontSee('url.searchParams', false);

        Livewire::test(\App\Filament\Resources\ProductResource\Pages\ViewProduct::class, ['record' => $product->id])
            ->assertSet('productTab', 'overview');
    }
}
