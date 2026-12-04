<?php

namespace Tests\Feature\Http;

use App\Filament\Pages\Login;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchForm;
use App\Filament\Resources\ProductSourceResource;
use App\Filament\Resources\ProductSourceResource\Pages\SearchProductSource;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Tag;
use App\Models\User;
use App\Support\BrandAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class PanelPrivacyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.name', class_basename(static::class));
        config()->set('services.discovery', [
            'enabled' => true,
            'base_url' => 'https://discovery.example.test',
            'api_key' => bin2hex(random_bytes(16)),
            'countries' => 'PL',
        ]);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_login_uses_the_configured_path_and_private_response_headers(): void
    {
        $login = route('filament.admin.auth.login', [], false);
        $this->assertSame('/'.trim(config('cenowiec.panel_path'), '/').'/login', $login);
        $this->assertStringNotContainsString('/admin', $login);

        $response = $this->get($login)
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertSee(BrandAssets::url(config('cenowiec.login_background')), false)
            ->assertSee(BrandAssets::url('favicon.ico'), false)
            ->assertSee('type="image/svg+xml"', false)
            ->assertSee('type="image/png"', false);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get('/admin/login')->assertNotFound();
    }

    public function test_brand_assets_and_manifest_stay_on_the_current_origin_and_port(): void
    {
        config()->set('app.asset_url', 'https://other-origin.test');

        $this->assertMatchesRegularExpression('~^/favicon\.ico\?v=[a-f0-9]{16}$~', BrandAssets::url('favicon.ico'));

        $this->get('http://localhost:8099/manifest.json')
            ->assertOk()
            ->assertJsonPath('start_url', route('filament.admin.pages.home-dashboard', [], false))
            ->assertJsonPath('icons.0.src', BrandAssets::url('images/icon.png'));
    }

    public function test_manifest_uses_the_configured_locale_without_setting_session_cookies(): void
    {
        config()->set('app.locale', 'pl');

        $response = $this->withSession(['ui_locale' => 'en'])->get('/manifest.json')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('lang', 'pl');

        $this->assertSame([], $response->headers->getCookies());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_login_preserves_application_session_data(): void
    {
        $user = User::factory()->create();
        session()->put('shopping_context', 'preserved');

        Livewire::test(Login::class)
            ->fillForm(['email' => $user->email, 'password' => 'password', 'remember' => false])
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertSame('preserved', session('shopping_context'));
    }

    public function test_search_phrases_are_restored_from_session_without_url_parameters(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $first = 'private search & email=shopper@example.test';
        $second = 'another private search';

        $form = Livewire::test(CreateViaSearchForm::class)
            ->assertStatus(200)
            ->fillForm(['keyword' => $first])
            ->assertStatus(200);
        $form
            ->call('save')
            ->assertHasNoErrors();
        $form->assertSet('searchQuery', $first);
        $this->assertArrayNotHasKey('searchQuery', $form->effects['url'] ?? []);

        $form->fillForm(['keyword' => $second])->assertSet('searchQuery', $first)->call('save')
            ->assertRedirect(ProductResource::getUrl('create'));
        $this->assertStringNotContainsString($second, $form->effects['redirect']);

        Livewire::test(CreateViaSearchForm::class)->assertSet('searchQuery', $second);
        Queue::assertPushed(CacheSearchResults::class);
    }

    public function test_search_state_is_separate_for_each_product(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $first = Product::factory()->create(['user_id' => $user->id, 'title' => 'First product']);
        $second = Product::factory()->create(['user_id' => $user->id, 'title' => 'Second product']);

        Livewire::test(CreateViaSearchForm::class, ['product' => $first])
            ->set('data.keyword', 'private first query')->call('save');

        Livewire::test(CreateViaSearchForm::class, ['product' => $second])
            ->assertSet('searchQuery', 'Second product');
    }

    public function test_source_search_redirects_without_the_query_and_keeps_source_state_separate(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $first = ProductSource::factory()->create(['user_id' => $user->id]);
        $second = ProductSource::factory()->create(['user_id' => $user->id]);

        Livewire::test(SearchProductSource::class, ['record' => $first->id])
            ->fillForm(['search_query' => 'private source query'])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(ProductSourceResource::getUrl('search', ['record' => $first]));

        Livewire::test(SearchProductSource::class, ['record' => $second->id])
            ->assertSet('searchQuery', null);
    }

    public function test_product_search_and_filters_work_without_being_synchronized_to_the_url(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $first = Product::factory()->create(['user_id' => $user->id, 'title' => 'Private unique title']);
        $second = Product::factory()->create(['user_id' => $user->id, 'title' => 'Other product']);

        $page = Livewire::test(ListProducts::class)
            ->searchTable('Private unique')
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$second]);

        foreach (['tableSearch', 'tableFilters', 'tableSortColumn', 'tableSortDirection', 'activeTab', 'paginators.page'] as $property) {
            $this->assertArrayNotHasKey($property, $page->effects['url'] ?? []);
        }

        Livewire::test(ListProducts::class)->assertSet('tableSearch', 'Private unique');
    }

    public function test_tag_navigation_uses_private_state_and_checks_tag_ownership(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $first = Product::factory()->create(['user_id' => $user->id]);
        $second = Product::factory()->create(['user_id' => $user->id]);
        $tag = Tag::factory()->create(['user_id' => $user->id]);
        $first->tags()->attach($tag);

        Livewire::test(ViewProduct::class, ['record' => $first->id])
            ->call('showProductsWithTag', $tag->id)
            ->assertRedirect(ProductResource::getUrl('index'));

        Livewire::test(ListProducts::class)
            ->assertCanSeeTableRecords([$first])
            ->assertCanNotSeeTableRecords([$second]);

        $foreign = Tag::factory()->create();
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(ViewProduct::class, ['record' => $first->id])
            ->call('showProductsWithTag', $foreign->id);
    }
}
