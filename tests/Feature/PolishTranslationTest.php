<?php

namespace Tests\Feature;

use App\Enums\LogLevels;
use App\Enums\Role;
use App\Filament\Pages\AppSettingsPage;
use App\Filament\Resources\ProductResource\Actions\CreateAction;
use App\Filament\Traits\FormHelperTrait;
use App\Models\User;
use App\Rules\PublicHttpUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;
use Tests\TestCase;

class PolishTranslationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.name', class_basename(static::class));
    }

    public function test_products_and_settings_render_in_the_selected_language(): void
    {
        $user = User::factory()->create(['role' => Role::Admin]);

        $this->actingAs($user)->withSession(['ui_locale' => 'pl', 'shopping_context' => 'preserved'])
            ->get(\App\Filament\Resources\ProductResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText('Dodaj produkt')
            ->assertDontSeeText('Add product');

        $this->get(AppSettingsPage::getUrl())
            ->assertOk()
            ->assertSeeText('Sztuczna inteligencja')
            ->assertSeeText('Ustawienia regionalne')
            ->assertSeeText('Dziennik zdarzeń')
            ->assertDontSeeText('Widownia')
            ->assertDontSeeText('Wycięcie lasu');

        $this->withSession(['ui_locale' => 'en'])->get(\App\Filament\Resources\ProductResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText('Add product');

        $this->assertSame('preserved', session('shopping_context'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_product_action_follows_the_current_interface_language(): void
    {
        $action = CreateAction::make();

        app()->setLocale('pl');
        $this->assertSame('Dodaj produkt', $action->getLabel());

        app()->setLocale('en');
        $this->assertSame('Add product', $action->getLabel());
    }

    public function test_create_buttons_on_resource_lists_follow_the_selected_language(): void
    {
        $user = User::factory()->create(['role' => Role::Admin]);
        $this->actingAs($user);

        foreach ([
            \App\Filament\Resources\UserResource::getUrl('index') => ['Dodaj użytkownika', 'Add user'],
            \App\Filament\Resources\TagResource::getUrl('index') => ['Dodaj tag', 'Add tag'],
            \App\Filament\Resources\StoreResource::getUrl('index') => ['Dodaj sklep', 'Add store'],
            \App\Filament\Resources\ProductSourceResource::getUrl('index') => ['Dodaj źródło produktów', 'Add product source'],
        ] as $url => [$polish, $english]) {
            $this->withSession(['ui_locale' => 'pl'])->get($url)
                ->assertOk()
                ->assertSeeText($polish)
                ->assertDontSeeText($english);

            $this->withSession(['ui_locale' => 'en'])->get($url)
                ->assertOk()
                ->assertSeeText($english)
                ->assertDontSeeText($polish);
        }

        $this->assertAuthenticatedAs($user);
    }

    public function test_settings_headings_and_log_retention_options_are_localized(): void
    {
        app()->setLocale('pl');
        $helper = new class
        {
            use FormHelperTrait;
        };
        $aiSection = $helper::makeSettingsSection('AI', 'integrations', 'ai');
        $this->assertSame('Sztuczna inteligencja', $aiSection->getHeading());

        $page = app(AppSettingsPage::class);
        $logging = (new ReflectionMethod($page, 'getLoggingSection'))->invoke($page);
        $retention = $logging->getChildComponents()[0];

        $this->assertSame('Dziennik zdarzeń', $logging->getHeading());
        $this->assertSame('30 dni', $retention->getOptions()[30]);
        $this->assertSame('Ustawienia regionalne', __('Locale'));

        app()->setLocale('en');
        $this->assertSame('AI', $aiSection->getHeading());
        $this->assertSame('30 days', $retention->getOptions()[30]);
    }

    public function test_polish_counts_use_all_three_plural_forms(): void
    {
        app()->setLocale('pl');

        foreach ([1 => '1 oferta', 2 => '2 oferty', 5 => '5 ofert', 12 => '12 ofert', 22 => '22 oferty', 25 => '25 ofert'] as $count => $expected) {
            $this->assertSame($expected, trans_choice(':count listing|:count listings', $count));
        }

        $this->assertSame('1 dzień', trans_choice(':count day|:count days', 1));
        $this->assertSame('30 dni', trans_choice(':count day|:count days', 30));
        $this->assertSame('2 strony', trans_choice(':count page|:count pages', 2));
        $this->assertSame('12 stron', trans_choice(':count page|:count pages', 12));
    }

    public function test_log_levels_and_service_names_have_correct_labels(): void
    {
        app()->setLocale('pl');

        $this->assertSame('Ostrzeżenie', LogLevels::Warning->getLabel());
        $this->assertSame('Błąd', LogLevels::Error->getLabel());
        $this->assertSame('Gotify', __('Gotify'));
        $this->assertSame('Pushover', __('Pushover'));
        $this->assertSame('Discord', __('Discord'));
        $this->assertSame('ntfy', __('ntfy'));
    }

    public function test_validation_errors_follow_the_interface_language(): void
    {
        app()->setLocale('pl');
        $validator = Validator::make(['url' => 'http://localhost/product'], ['url' => [new PublicHttpUrl]]);

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('hosta wewnętrznego', $validator->errors()->first('url'));

        app()->setLocale('en');
        $validator = Validator::make(['url' => 'http://localhost/product'], ['url' => [new PublicHttpUrl]]);

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('internal or reserved host', $validator->errors()->first('url'));
    }
}
