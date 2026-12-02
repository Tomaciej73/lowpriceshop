<?php

namespace Tests\Feature\Http;

use App\Actions\AddUrlsToProductAction;
use App\Enums\Role;
use App\Filament\Forms\VariantFilterFields;
use App\Filament\Pages\AppSettingsPage;
use App\Filament\Pages\Register;
use App\Filament\Pages\Auth\VerifyEmail;
use App\Filament\Pages\StatusPage;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductSourceResource;
use App\Filament\Resources\StoreResource;
use App\Filament\Resources\UserResource;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Store;
use App\Models\Url;
use App\Models\User;
use App\Models\AccountMailDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Traits\ScraperTrait;

class PublicApplicationTest extends TestCase
{
    use RefreshDatabase;
    use ScraperTrait;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.name', class_basename(static::class));
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
    }

    public function test_guests_see_a_localized_home_page_with_login_and_registration(): void
    {
        $this->withSession(['ui_locale' => 'pl'])->get(route('home'))
            ->assertOk()
            ->assertSeeText('Obserwuj ceny.')
            ->assertSeeText('Załóż konto')
            ->assertSee(route('filament.admin.auth.login'))
            ->assertSee(route('filament.admin.auth.register'))
            ->assertDontSee('laravel.com');

        $this->withSession(['ui_locale' => 'en'])->get(route('home'))
            ->assertOk()
            ->assertSeeText('Keep an eye on prices.')
            ->assertSeeText('Create an account');
    }

    public function test_registration_page_uses_the_shared_branding_and_polish_labels(): void
    {
        $this->withSession(['ui_locale' => 'pl'])->get(route('filament.admin.auth.register'))
            ->assertOk()
            ->assertSeeText('Wyświetlana nazwa')
            ->assertSeeText('Adres e-mail')
            ->assertSeeText('Potwierdź hasło')
            ->assertSeeText('Zarejestruj się')
            ->assertSee('auth-scene.svg', false)
            ->assertSee(route('home'));
    }

    private function registrationData(array $overrides = []): array
    {
        return array_replace([
            'name' => 'New customer',
            'email' => 'new@example.test',
            'password' => 'test-only-password-123',
            'passwordConfirmation' => 'test-only-password-123',
        ], $overrides);
    }

    public function test_registration_always_creates_a_regular_user_and_opens_their_dashboard(): void
    {
        session()->put('shopping_context', 'preserved');
        session()->put('url.intended', UserResource::getUrl('index'));

        $component = Livewire::test(Register::class)
            ->fillForm($this->registrationData(['email' => ' NEW@EXAMPLE.TEST ']))
            ->set('data.role', Role::Admin->value)
            ->set('data.settings', ['is_admin' => true])
            ->set('data.email_verified_at', now()->toDateTimeString())
            ->call('register')
            ->assertHasNoFormErrors()
            ->assertRedirect(route('filament.admin.auth.verify-email'));

        $user = User::query()->where('email', 'new@example.test')->sole();
        $this->assertSame(Role::User, $user->role);
        $this->assertTrue(Hash::check('test-only-password-123', $user->password));
        $this->assertNotSame('test-only-password-123', $user->password);
        $this->assertEmpty($user->settings);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(0, User::query()->where('role', Role::Admin)->count());
        $this->assertGuest();
        $code = AccountMailDelivery::query()->sole()->payload['code'];
        Livewire::test(VerifyEmail::class)->fillForm(['code' => $code])->call('verify')
            ->assertHasNoFormErrors()->assertRedirect(route('filament.admin.pages.home-dashboard'));
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame('preserved', session('shopping_context'));
        $this->assertStringNotContainsString($user->email, $component->effects['redirect']);
        $this->get(route('filament.admin.pages.home-dashboard'))->assertOk();
    }

    public static function invalidRegistration(): array
    {
        return [
            'missing name' => [['name' => ''], ['name' => 'required']],
            'invalid email' => [['email' => 'not-an-email'], ['email' => 'email']],
            'weak password' => [['password' => 'short', 'passwordConfirmation' => 'short'], ['password']],
            'password confirmation' => [['passwordConfirmation' => 'different'], ['password']],
        ];
    }

    #[DataProvider('invalidRegistration')]
    public function test_invalid_registration_does_not_create_an_account(array $overrides, array $errors): void
    {
        Livewire::test(Register::class)
            ->fillForm($this->registrationData($overrides))
            ->call('register')
            ->assertHasFormErrors($errors);

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
    }

    public function test_existing_email_is_rejected_after_normalization(): void
    {
        User::factory()->create(['email' => 'new@example.test']);

        Livewire::test(Register::class)
            ->fillForm($this->registrationData(['email' => 'NEW@EXAMPLE.TEST']))
            ->call('register')
            ->assertHasFormErrors(['email' => 'unique']);

        $this->assertDatabaseCount('users', 1);
        $this->assertGuest();
    }

    public function test_registration_can_be_closed_without_disabling_login(): void
    {
        config()->set('cenowiec.registration_enabled', false);

        $this->get(route('home'))->assertOk()
            ->assertDontSee(route('filament.admin.auth.register'))
            ->assertSee(route('filament.admin.auth.login'));
        $this->get(route('filament.admin.auth.register'))->assertNotFound();
        $this->get(route('filament.admin.auth.login'))->assertOk();
    }

    public function test_registration_is_throttled_after_repeated_attempts(): void
    {
        config()->set('account_security.limits.auth', 2);
        $form = Livewire::test(Register::class);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $form->fillForm($this->registrationData(['email' => 'invalid']))
                ->call('register')
                ->assertHasFormErrors(['email']);
        }

        $form->fillForm($this->registrationData())->call('register');
        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
        $form->assertHasFormErrors(['email']);
    }

    public function test_regular_users_see_only_their_products_and_cannot_open_admin_pages(): void
    {
        $user = User::factory()->create();
        $own = Product::factory()->create(['user_id' => $user->id, 'title' => 'My private product']);
        $foreign = Product::factory()->create(['title' => 'Someone elses private product']);
        $this->actingAs($user);

        $this->get(route('home'))->assertOk()->assertSeeText('My dashboard');
        $this->get(ProductResource::getUrl('index'))
            ->assertOk()
            ->assertSeeText($own->title)
            ->assertDontSeeText($foreign->title);
        $this->get(ProductResource::getUrl('view', ['record' => $foreign]))->assertForbidden();

        foreach ([StoreResource::getUrl('index'), ProductSourceResource::getUrl('index'), UserResource::getUrl('index'), AppSettingsPage::getUrl(), StatusPage::getUrl()] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_regular_users_cannot_access_configuration_apis_even_with_a_wildcard_token(): void
    {
        $user = User::factory()->create();
        $store = Store::factory()->create();
        $source = ProductSource::factory()->create(['user_id' => $user->id, 'store_id' => $store->id]);
        $token = $user->createToken('test-only', ['*'])->plainTextToken;
        $this->withToken($token);

        foreach (['/api/stores', '/api/stores/'.$store->id, '/api/product-sources', '/api/product-sources/'.$source->id.'/search/phone'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->postJson('/api/stores', [])->assertForbidden();
        $this->postJson('/api/product-sources', [])->assertForbidden();
        $this->assertDatabaseCount('stores', 1);
    }

    public function test_admin_tokens_still_access_configuration_apis(): void
    {
        $admin = User::factory()->admin()->create();
        $this->withToken($admin->createToken('test-only', ['*'])->plainTextToken);

        $this->getJson('/api/stores')->assertOk();
        $this->getJson('/api/product-sources')->assertOk();
    }

    public function test_configuration_api_requests_without_authentication_are_rejected(): void
    {
        Auth::forgetGuards();
        $this->getJson('/api/stores')->assertUnauthorized();
        $this->getJson('/api/product-sources')->assertUnauthorized();
    }

    public function test_regular_users_can_add_a_product_and_automatically_detect_its_store(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->mockScrapeSchema('199.99', 'A product to watch', 'https://93.184.216.34/image.png');

        Livewire::test(CreateProduct::class)
            ->fillForm(['url' => 'https://93.184.216.34/item', 'create_store' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->sole();
        $this->assertSame($user->id, $product->user_id);
        $this->assertSame('A product to watch', $product->title);
        $this->assertCount(1, $product->urls);
        $this->assertDatabaseCount('stores', 1);
        $this->get(StoreResource::getUrl('index'))->assertForbidden();
    }

    public static function privateProductUrls(): array
    {
        return [
            'localhost' => ['http://localhost/internal'],
            'loopback' => ['http://127.0.0.1/internal'],
            'private network' => ['http://10.0.0.1/internal'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'non-http scheme' => ['ftp://93.184.216.34/item'],
        ];
    }

    #[DataProvider('privateProductUrls')]
    public function test_product_inputs_reject_internal_addresses_before_fetching(string $url): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Livewire::test(CreateProduct::class)
            ->fillForm(['url' => $url, 'create_store' => true])
            ->call('create')
            ->assertHasFormErrors(['url']);

        $this->withToken($user->createToken('test-only', ['*'])->plainTextToken)
            ->postJson('/api/products', ['title' => 'Private target', 'url' => $url])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['url']);

        $this->assertFalse(AddUrlsToProductAction::isValidUrl($url));
        $this->assertNull(VariantFilterFields::detect($url));
        $this->assertFalse(Url::createFromUrl($url, userId: $user->id));
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('stores', 0);
        Http::assertNothingSent();
    }
}
