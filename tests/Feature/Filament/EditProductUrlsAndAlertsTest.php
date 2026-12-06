<?php

namespace Tests\Feature\Filament;

use App\Enums\AvailabilityAlertScope;
use App\Enums\StockStatus;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Widgets\ProductNotifications;
use App\Filament\Resources\ProductResource\Widgets\ProductUrlStats;
use App\Filament\Resources\ProductResource\Widgets\UrlsTableWidget;
use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The URLs and Alerts tabs of the product edit form.
 */
class EditProductUrlsAndAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_each_listing_shows_its_last_price_and_check_status(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [30, 20])
            ->create(['user_id' => $this->user->id]);
        // Today's check recorded the newest price.
        $product->urls()->first()->prices()->latest('id')->first()->update(['created_at' => now()]);
        $product->updatePriceCache();

        Livewire::test(UrlsTableWidget::class, ['record' => $product->fresh()])
            ->assertSee('$20.00')
            ->assertSee('Checked')
            ->assertDontSee('Check failed')
            ->assertSee('URL')
            ->assertDontSee('>Url<', false);
    }

    public function test_a_failed_check_says_so_in_words(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [30, 20])
            ->create(['user_id' => $this->user->id]);
        // The newest price is 3 days old, so the last check did not record a price.
        $product->urls()->first()->prices()->update(['created_at' => now()->subDays(3)]);
        $product->updatePriceCache();

        Livewire::test(UrlsTableWidget::class, ['record' => $product->fresh()])
            ->assertSee('Check failed');
    }

    public function test_the_pack_badge_says_what_it_counts(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/pack', [70, 60], 10)
            ->addUrlWithPrices('https://example.org/single', [8, 7])
            ->create(['user_id' => $this->user->id, 'unit_of_measure' => 'tablets']);

        Livewire::test(UrlsTableWidget::class, ['record' => $product->fresh()])
            ->assertSee('Pack of 10 tablets')
            ->assertDontSee('Pack of 1 ');
    }

    public function test_the_table_says_that_listing_changes_save_at_once(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);

        Livewire::test(UrlsTableWidget::class, ['record' => $product])
            ->assertSee('Changes to listings save straight away.');
    }

    public function test_deleting_a_listing_names_the_store_and_its_history(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [30, 20])
            ->create(['user_id' => $this->user->id]);
        /** @var Url $url */
        $url = $product->urls()->first();

        $action = Livewire::test(UrlsTableWidget::class, ['record' => $product])
            ->mountTableAction('delete', $url)
            ->instance()
            ->getMountedTableAction();

        $this->assertSame('Delete the '.$url->store->name.' listing?', $action->getModalHeading());
        $this->assertSame('Its 2 recorded prices are deleted too.', $action->getModalDescription());
    }

    public function test_the_alerts_tab_shows_the_prices_the_target_compares_with(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', array_merge(array_fill(0, 30, 100.0), [90.0]))
            ->create(['user_id' => $this->user->id]);
        $store = $product->fresh()->getPriceCache()->first()->getStoreName();

        $this->get(ProductResource::getUrl('edit', ['record' => $product]))
            ->assertOk()
            ->assertSee('Cheapest in stock today: $90.00 at '.$store)
            ->assertSee('12-month low: $90.00')
            ->assertSee('Compares the price you pay, not the unit price.');
    }

    public function test_the_panel_warns_before_leaving_unsaved_changes(): void
    {
        $this->assertTrue(Filament::getPanel('admin')->hasUnsavedChangesAlerts());
    }

    public function test_product_edit_sets_the_same_availability_scope_as_the_offer_action(): void
    {
        Notification::fake();
        $product = Product::factory()->for($this->user)->create([
            'notify_in_stock' => true,
            'notify_price' => null,
            'notify_percent' => null,
        ]);
        $first = Url::factory()->for($product)->create([
            'store_id' => null,
            'availability' => StockStatus::OutOfStock,
            'notify_when_available' => true,
        ]);
        $second = Url::factory()->for($product)->withPrices([100, 90])->create();

        Livewire::test(ProductUrlStats::class, ['record' => $product])
            ->assertSeeText('Availability alert settings')
            ->assertDontSeeText('Disable this availability alert')
            ->callAction('stockAlert', arguments: ['url' => $first->id, 'enabled' => false])
            ->assertNotified('Availability alerts cover all monitored offers');
        $this->assertTrue($first->fresh()->notify_when_available);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.availability_alert_scope', AvailabilityAlertScope::All->value)
            ->fillForm([
                'availability_alert_scope' => AvailabilityAlertScope::Selected->value,
                'availability_alert_urls' => [(string) $second->id],
            ])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame([$second->id], $product->fresh()->availabilityAlertUrls()->pluck('id')->all());
        Livewire::test(ProductUrlStats::class, ['record' => $product->fresh()])
            ->callAction('stockAlert', arguments: ['url' => $first->id, 'enabled' => true])
            ->assertDispatchedTo(ProductNotifications::class, ProductNotifications::AVAILABILITY_UPDATED_EVENT);
        $this->assertTrue($first->fresh()->notify_when_available);
        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->assertSet('data.availability_alert_scope', AvailabilityAlertScope::Selected->value)
            ->fillForm(['availability_alert_scope' => AvailabilityAlertScope::Off->value])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(AvailabilityAlertScope::Off, $product->fresh()->availabilityAlertScope());
        $this->assertFalse($first->fresh()->notify_when_available);
        $this->assertFalse($second->fresh()->notify_when_available);
        Notification::assertNothingSent();
    }

    public function test_product_edit_rejects_an_alert_for_another_accounts_offer(): void
    {
        $product = Product::factory()->for($this->user)->create(['notify_in_stock' => true]);
        $own = Url::factory()->for($product)->create();
        $other = Url::factory()->create();

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm([
                'availability_alert_scope' => AvailabilityAlertScope::Selected->value,
                'availability_alert_urls' => [(string) $other->id],
            ])
            ->call('save')->assertHasFormErrors(['availability_alert_urls']);

        $this->assertSame(AvailabilityAlertScope::All, $product->fresh()->availabilityAlertScope());
        $this->assertSame([$own->id], $product->fresh()->availabilityAlertUrls()->pluck('id')->all());
        $this->assertFalse($other->fresh()->notify_when_available);
    }

    public function test_a_confirmed_unavailable_offer_without_history_shows_its_stock_state(): void
    {
        $product = Product::factory()->for($this->user)->create();
        Url::factory()->for($product)->create([
            'store_id' => null,
            'availability' => StockStatus::OutOfStock,
            'last_checked_at' => now(),
            'last_check_failed' => false,
        ]);

        Livewire::test(UrlsTableWidget::class, ['record' => $product])
            ->assertSee('Out of stock')
            ->assertDontSee('Waiting for the first price')
            ->assertDontSee('Check failed');
    }

    /**
     * The phone menu copies of the header actions have no shortcuts, so one
     * key press runs an action once.
     */
    public function test_text_selection_is_not_overridden_and_check_shortcut_is_bound_once(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);

        $html = $this->get(ProductResource::getUrl('edit', ['record' => $product]))->getContent();
        $this->assertSame(0, substr_count($html, 'mod-a'));

        $html = $this->get(ProductResource::getUrl('view', ['record' => $product]))->getContent();
        $this->assertSame(0, substr_count($html, 'mod-a'));
        $this->assertSame(1, substr_count($html, 'mod-f'));
    }

    public function test_a_listing_whose_first_check_failed_says_so(): void
    {
        $product = Product::factory()->create(['user_id' => $this->user->id]);
        Url::factory()->for($product)->create(['last_checked_at' => now(), 'last_check_failed' => true]);
        $product->updatePriceCache();

        Livewire::test(UrlsTableWidget::class, ['record' => $product->fresh()])
            ->assertSee('Check failed')
            ->assertDontSee('Not checked yet');
    }

    public function test_a_failed_check_gives_the_age_of_the_last_price(): void
    {
        $product = Product::factory()
            ->addUrlWithPrices('https://example.com/item', [30, 20])
            ->create(['user_id' => $this->user->id]);
        $url = $product->urls()->first();
        $url->prices()->update(['created_at' => now()->subDays(3)]);
        $url->update(['last_checked_at' => now(), 'last_check_failed' => true]);
        $product->updatePriceCache();

        Livewire::test(UrlsTableWidget::class, ['record' => $product->fresh()])
            ->assertSee('Check failed · last price 3d ago');
    }
}
