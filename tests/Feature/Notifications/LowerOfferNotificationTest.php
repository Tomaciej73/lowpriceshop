<?php

namespace Tests\Feature\Notifications;

use App\Filament\Resources\NotificationHistoryResource;
use App\Models\Product;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Notifications\LowerOfferNotification;
use App\Services\Dashboard\DashboardSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LowerOfferNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_best_offer_is_visible_in_history_and_dashboard_in_both_languages_only_to_its_owner(): void
    {
        $user = User::factory()->create(['ui_locale' => 'pl']);
        $other = User::factory()->create();
        $product = Product::factory()->for($user)->create(['title' => 'Smartmi Humidifier 3 Lite',
            'notify_price' => null, 'notify_percent' => null]);
        $store = Store::factory()->create(['name' => 'New store']);
        $url = Url::factory()->for($store)->for($product)->create();
        $price = $url->updatePrice(329);
        $user->notify(new LowerOfferNotification($url, $price, '379,00 zł', 'Previous store'));

        $this->actingAs($user);
        $this->assertSame(1, NotificationHistoryResource::getEloquentQuery()->count());
        $record = NotificationHistoryResource::getEloquentQuery()->sole();
        app()->setLocale('pl');
        $this->assertStringContainsString('Znaleziono tańszą ofertę', $record->data['title']);
        $sections = new DashboardSections($user);
        $this->assertSame(1, $sections->recentAlertCount());
        $this->assertStringContainsString('Znaleziono tańszą ofertę', $sections->recentAlerts()[0]['title']);
        app()->setLocale('en');
        $this->assertStringContainsString('A cheaper offer was found', $record->data['title']);
        $this->assertStringContainsString('A cheaper offer was found', $sections->recentAlerts()[0]['title']);
        $this->assertStringContainsString('/products/'.$product->id, $sections->recentAlerts()[0]['url']);

        $this->actingAs($other);
        $this->assertSame(0, NotificationHistoryResource::getEloquentQuery()->count());
        $this->assertSame(0, (new DashboardSections($other))->recentAlertCount());
    }
}
