<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\StoreResource;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\ApplicationOrigin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\DomCrawler\Crawler;
use Tests\TestCase;

class QaRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_ctrl_a_is_reserved_for_text_selection_on_product_edit(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $product = Product::factory()->create(['user_id' => $user->id]);
        $this->get(ProductResource::getUrl('edit', ['record' => $product]))->assertOk()->assertDontSee('x-mousetrap.global.mod-a', false);
    }

    public function test_product_tabs_expose_boolean_selection_state(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $html = $this->get(ProductResource::getUrl())->assertOk()->getContent();
        $tabs = (new Crawler($html))->filter('[role="tab"]');
        $this->assertGreaterThan(0, $tabs->count());
        foreach ($tabs as $tab) {
            $this->assertContains($tab->getAttribute('aria-selected'), ['true', 'false']);
        }
    }

    public function test_each_store_action_menu_has_an_accessible_name(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        Store::factory()->create(['name' => '[TEST QA] Sklep']);
        $html = $this->get(StoreResource::getUrl())->assertOk()->getContent();
        $menus = (new Crawler($html))->filter('button.fi-ac-icon-btn-group');
        $this->assertGreaterThan(0, $menus->count());
        foreach ($menus as $menu) {
            $this->assertNotEmpty($menu->getAttribute('aria-label'));
        }
    }

    public function test_configured_https_origin_does_not_depend_on_proxy_or_host_headers(): void
    {
        config(['app.url' => 'https://offers.example.test']);
        URL::setRequest(Request::create('http://untrusted.example.test/panel/login'));
        ApplicationOrigin::apply();
        $this->assertStringStartsWith('https://offers.example.test/', route('filament.admin.auth.login'));
        $this->assertSame('https://offers.example.test/example', url('/example'));
        $this->assertTrue(config('session.secure'));
    }

    public function test_bare_production_hostname_is_normalized_to_https(): void
    {
        app()->detectEnvironment(fn () => 'production');
        config(['app.url' => 'offers.example.test/']);
        ApplicationOrigin::apply();
        $this->assertSame('https://offers.example.test', config('app.url'));
        $this->assertSame('https://offers.example.test/example', url('/example'));
    }

    public function test_explicit_local_http_origin_and_port_are_preserved(): void
    {
        config(['app.url' => 'http://localhost:8765/']);
        ApplicationOrigin::apply();
        $this->assertSame('http://localhost:8765/example', url('/example'));
    }

    public function test_panel_emits_one_consistent_frame_policy(): void
    {
        $this->get(route('filament.admin.auth.login'))->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
