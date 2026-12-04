<?php

namespace Tests\Feature;

use App\Filament\Pages\Register;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchTable;
use App\Livewire\LocaleSwitcher;
use App\Livewire\PanelChrome;
use App\Livewire\SearchLog;
use App\Models\User;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Notifications\AddUrlFailedNotification;
use App\Models\Product;
use App\Services\Localization\UiMessage;
use App\Services\SearchService;
use App\Services\Accounts\AccountSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\TestCase;

class LocaleRuntimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_search_messages_keep_keys_and_translate_parameters_without_changing_user_text(): void
    {
        app()->setLocale('pl');
        Log::spy();
        $service = (new SearchService('Ready to search'))->setUseLaravelLog(true);
        $service->log('Starting research for: :query', parameters: ['query' => 'Ready to search']);
        Log::shouldHaveReceived('info')->with('Rozpoczynam wyszukiwanie: Ready to search', []);
        $entry = $service->getLog()[0];
        $this->assertSame('Starting research for: :query', $entry['message_key']);
        $this->assertSame('Ready to search', $entry['parameters']['query']);
        $view = Livewire::test(SearchLog::class, ['messages' => [$entry], 'complete' => true]);
        $view->assertSee('Rozpoczynam wyszukiwanie: Ready to search');
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        $view->call('$refresh');
        $this->assertStringContainsString('Starting research for: Ready to search', $view->html(), 'locale='.app()->getLocale().' text='.strip_tags($view->html()));
        $view->assertDontSee('Rozpoczynam wyszukiwanie');
    }

    public function test_historical_polish_search_entries_can_be_rendered_in_english(): void
    {
        $legacy = ['message' => 'Liczba używanych źródeł produktów: 3', 'timestamp' => now()->toDateTimeString()];
        $this->assertSame('Using 3 product sources', UiMessage::render($legacy, 'en'));
        $this->assertSame('Liczba używanych źródeł produktów: 3', UiMessage::render($legacy, 'pl'));
        $this->assertSame('User content that is not a translation', UiMessage::render('User content that is not a translation', 'pl'));
    }

    public function test_switching_language_revalidates_existing_errors_and_preserves_unsaved_form_values(): void
    {
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        $form = Livewire::test(Register::class)->fillForm([
            'name' => 'Unsaved name', 'email' => 'invalid-address',
            'password' => 'Long-test-password-2026!', 'passwordConfirmation' => 'Long-test-password-2026!',
        ])->call('register')->assertHasFormErrors(['email']);
        $before = $form->get('data');
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        $form->call('$refresh')->assertHasFormErrors(['email']);
        $this->assertSame($before, $form->get('data'));
        $message = $form->instance()->getErrorBag()->first('data.email');
        $this->assertStringContainsString('email', strtolower($message));
        $this->assertStringNotContainsString('prawidłowym', $message);
        $this->assertGuest();
    }

    public function test_topbar_sidebar_and_saved_user_preference_follow_the_selected_language(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        $topbar = Livewire::test(PanelChrome::class, ['area' => 'topbar'])->assertSee('Dodaj produkt');
        $sidebar = Livewire::test(PanelChrome::class, ['area' => 'sidebar'])->assertSee('Produkty');
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        $topbar->call('$refresh')->assertSee('Add product')->assertDontSee('Dodaj produkt');
        $sidebar->call('$refresh')->assertSee('Products')->assertDontSee('Produkty');
        $this->assertSame('en', $user->fresh()->preferredLocale());
        $this->assertAuthenticatedAs($user);
    }

    public function test_stored_notifications_change_language_without_modifying_the_saved_record(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create(['title' => 'Product name stays unchanged']);
        app()->setLocale('pl');
        $user->notify(new AddUrlFailedNotification($product, 'https://shop.example.test/p/1'));
        $notification = $user->notifications()->sole();
        $raw = $notification->getRawOriginal('data');
        $this->assertStringContainsString('Nie można dodać', $notification->data['title']);
        app()->setLocale('en');
        $this->assertStringContainsString('Unable to add URL', $notification->data['title']);
        $this->assertStringContainsString('Product name stays unchanged', $notification->data['title']);
        $notification->markAsRead();
        $this->assertSame($raw, $notification->fresh()->getRawOriginal('data'));
    }

    public function test_visible_toasts_and_their_actions_follow_the_selected_language(): void
    {
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        \Filament\Notifications\Notification::make('locale-test')
            ->title(__('Search job dispatched'))
            ->body(__('Please try again shortly.'))
            ->actions([\Filament\Notifications\Actions\Action::make('undo')->label(__('Undo'))])
            ->persistent()->send();
        $toasts = Livewire::test(\Filament\Notifications\Livewire\Notifications::class)
            ->assertSee('Dodano wyszukiwanie do kolejki');
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        $toasts->call('$refresh')->assertSee('Search job dispatched')
            ->assertSee('Please try again shortly.')->assertSee('Undo');
        $this->assertSame('en', app()->getLocale());
    }

    public function test_native_package_search_labels_are_correct_for_both_locales_in_one_process(): void
    {
        app()->setLocale('pl');
        $this->assertSame('Szukaj produktów, sklepów, adresów URL', __('filament-panels::global-search.field.placeholder'));
        app()->setLocale('en');
        $this->assertSame('Search products, stores, URLs', __('filament-panels::global-search.field.placeholder'));
    }

    public function test_cached_form_actions_table_headings_and_filters_use_the_new_locale_before_booting(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        $form = Livewire::test(CreateProduct::class)
            ->fillForm(['url' => 'https://shop.example.test/unsaved-product'])
            ->assertSee('Utwórz i utwórz kolejny');
        $table = Livewire::test(CreateViaSearchTable::class, ['searchQuery' => 'Unchanged query'])
            ->assertSee('Wybierz wyniki, które chcesz dodać do nowego produktu')
            ->assertSee('Bez limitu');
        $draft = $form->get('data');

        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        $form->call('$refresh')->assertSee('Create &amp; create another', escape: false)->assertDontSee('Utwórz i utwórz kolejny');
        $table->call('$refresh')->assertSee('Search results for')->assertSee('Select the results you want to add to a new product')
            ->assertSee('No limit')->assertDontSee('Bez limitu');
        $this->assertSame($draft, $form->get('data'));

        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        $form->call('$refresh')->assertSee('Utwórz i utwórz kolejny');
        $table->call('$refresh')->assertSee('Wybierz wyniki, które chcesz dodać do nowego produktu')->assertSee('Bez limitu');
    }

    public function test_login_restores_the_account_language_and_respects_an_explicit_guest_choice(): void
    {
        $user = User::factory()->create(['ui_locale' => 'en']);
        session()->forget('ui_locale');
        auth()->login($user);
        $this->assertSame('en', session('ui_locale'));
        $this->assertSame('en', app()->getLocale());

        auth()->logout();
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'pl');
        auth()->login($user);
        $this->assertSame('pl', session('ui_locale'));
        $this->assertSame('pl', $user->fresh()->preferredLocale());
    }

    public function test_account_email_uses_the_recipient_language_independently_of_the_request_locale(): void
    {
        $user = User::factory()->create(['ui_locale' => 'en']);
        app()->setLocale('pl');
        app(AccountSecurity::class)->issue($user, AccountChallenge::RESET);
        $this->assertSame('en', AccountMailDelivery::where('user_id', $user->id)->sole()->payload['locale']);
        $this->assertSame('pl', app()->getLocale());
    }

    public function test_polling_with_an_older_session_does_not_restore_the_previous_account_language(): void
    {
        $user = User::factory()->create(['ui_locale' => 'pl']);
        $this->actingAs($user)->withSession(['ui_locale' => 'en']);
        $this->get(\App\Filament\Resources\ProductResource::getUrl('index'))
            ->assertOk()->assertSeeText('Dodaj produkt')->assertDontSeeText('Add product');

        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');
        session()->put('ui_locale', 'pl');
        \App\Services\Localization\UiLocale::applyPreference();
        $this->assertSame('en', app()->getLocale());
        $this->assertSame('en', $user->fresh()->ui_locale);
    }

    public function test_render_restores_the_account_language_after_an_inner_snapshot_changed_it(): void
    {
        $this->actingAs(User::factory()->create(['ui_locale' => 'pl']));
        Livewire::test(NestedLocaleSnapshotFixture::class)->call('restoreNestedSnapshotLocale')
            ->assertSee('Gdzie kupić')->assertDontSee('Where to buy');
    }

    public function test_referenced_package_messages_have_native_polish_and_english_entries(): void
    {
        $keys = [];
        foreach ([app_path(), resource_path('views')] as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') continue;
                preg_match_all('/\b(?:__|trans|trans_choice)\(\s*[\'\"]([^\'\"\n]*::[^\'\"\n]*)[\'\"]/', $file->getContents(), $matches);
                $keys = array_merge($keys, $matches[1]);
            }
        }
        $this->assertNotEmpty($keys);
        foreach (array_unique($keys) as $key) {
            foreach (['pl', 'en'] as $locale) {
                $this->assertTrue(Lang::hasForLocale($key, $locale), 'Missing '.$locale.' package translation: '.$key);
            }
        }
    }
}

class NestedLocaleSnapshotFixture extends \Livewire\Component
{
    public function restoreNestedSnapshotLocale(): void
    {
        app()->setLocale('en');
    }

    public function render(): string
    {
        return '<div>{{ __("Where to buy") }}</div>';
    }
}
