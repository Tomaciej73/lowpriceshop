<?php

namespace Tests\Feature\Services;

use App\Filament\Pages\AppSettingsPage;
use App\Filament\Resources\ProductResource\Widgets\CreateViaSearchForm;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\User;
use App\Services\Ai\ChatGptPlan;
use App\Services\Helpers\IntegrationHelper;
use App\Services\Helpers\SettingsHelper;
use Firebase\JWT\JWT;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ChatGptPlanTest extends TestCase
{
    use RefreshDatabase;

    private const QUERY = 'Smartmi Humidifier 3 Lite';

    private const MODEL = 'test-plan-model';

    private const ACCESS_TOKEN = 'fixture-oauth-access';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/chatgpt-plan/'.Str::uuid());
        config([
            'chatgpt_plan.enabled' => true,
            'chatgpt_plan.bind_host' => '127.0.0.1',
            'chatgpt_plan.directory' => $this->directory,
            'app.url' => 'http://127.0.0.1:8080',
            'services.discovery.enabled' => false,
            'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search',
            'search_offers.followup_max_queries' => 0,
            'search_offers.followup_min_stores' => 2,
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_connection_is_available_only_to_admins_on_the_explicit_local_instance(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $endpoint = config('app.url').route('chatgpt-plan.connect', absolute: false);

        $this->actingAs($user)->withSession(['account.auth_version' => (int) $user->auth_version])
            ->get($endpoint)->assertForbidden();

        $this->actingAs($admin)->withSession(['account.auth_version' => (int) $admin->auth_version]);
        Livewire::test(AppSettingsPage::class)->assertSee('ChatGPT Plus test')->assertSee('Connect with ChatGPT');

        config(['chatgpt_plan.bind_host' => '0.0.0.0']);
        $this->get($endpoint)->assertForbidden();
        Livewire::test(AppSettingsPage::class)->assertDontSee('Connect with ChatGPT');

        config(['chatgpt_plan.bind_host' => '127.0.0.1', 'chatgpt_plan.enabled' => false]);
        $this->get($endpoint)->assertForbidden();

        Http::assertNothingSent();
        $this->assertFalse(File::exists($this->directory));
    }

    public function test_production_oauth_requires_a_private_loopback_installation_and_enabled_ai(): void
    {
        app()->instance('env', 'production');
        $plan = app(ChatGptPlan::class);
        $disabled = $plan->available();

        IntegrationHelper::setSettings(['ai' => ['enabled' => true]]);
        Once::flush();
        try {
            $directLoopback = $plan->available();

            $publicUrl = 'https://cenowiec.example.test';
            $loopback = config('app.url');
            config(['app.url' => $publicUrl]);
            $publicOnly = $plan->available();
            config(['chatgpt_plan.loopback_url' => $loopback]);

            $this->assertSame([false, true, false, true], [$disabled, $directLoopback, $publicOnly, $plan->available()]);
            $admin = User::factory()->admin()->create();
            $endpoint = route('chatgpt-plan.connect', absolute: false);
            $this->actingAs($admin)->withSession(['account.auth_version' => (int) $admin->auth_version]);
            $this->get($publicUrl.$endpoint)->assertForbidden();
            $response = $this->get($loopback.$endpoint)->assertRedirect();
            parse_str((string) parse_url($response->baseResponse->headers->get('Location'), PHP_URL_QUERY), $params);
            $this->assertSame($loopback.route('chatgpt-plan.callback', absolute: false), $params['redirect_uri']);
        } finally {
            SettingsHelper::$settings = null;
            Once::flush();
        }

        Http::assertNothingSent();
    }

    public function test_verified_test_accounts_inherit_usage_but_cannot_manage_the_admin_connection(): void
    {
        app()->instance('env', 'production');
        $admin = User::factory()->admin()->create();
        $existing = User::factory()->create();
        $unverified = User::factory()->unverified()->create();
        $outsider = User::factory()->create();
        $newEmail = 'new-test-account@example.test';
        config([
            'chatgpt_plan.loopback_url' => config('app.url'),
            'app.url' => 'https://cenowiec.example.test',
            'chatgpt_plan.test_owner_email' => $admin->email,
            'chatgpt_plan.test_emails' => [$existing->email, $newEmail, $unverified->email],
        ]);
        IntegrationHelper::setSettings(['ai' => ['enabled' => true]]);
        Once::flush();
        try {
            $this->linkPlan($admin);
            $plan = app(ChatGptPlan::class);
            $new = User::factory()->create(['email' => $newEmail]);
            $connection = $plan->status($admin)['id'];

            $this->assertSame($connection, $plan->searchConnectionId($existing));
            $this->assertSame($connection, $plan->searchConnectionId($new));
            $this->assertNull($plan->status($new));
            $this->assertNull($plan->searchConnectionId($unverified));
            $this->assertNull($plan->searchConnectionId($outsider));
            $this->assertNull($plan->credentials($outsider->id, $connection));
            $this->assertSame(self::ACCESS_TOKEN, $plan->credentials($new->id, $connection)['access_token']);
            $this->actingAs($new)->withSession(['account.auth_version' => (int) $new->auth_version])
                ->get(config('chatgpt_plan.loopback_url').route('chatgpt-plan.connect', absolute: false))->assertForbidden();

            $queue = Queue::fake();
            $product = Product::factory()->create(['title' => self::QUERY, 'user_id' => $new->id]);
            Livewire::test(CreateViaSearchForm::class, ['product' => $product])
                ->assertSee('Use ChatGPT for this search')
                ->set('data.use_chatgpt_plan', true)
                ->assertSet('data.use_chatgpt_plan', true)
                ->call('save')->assertHasNoErrors();
            $job = $queue->pushed(CacheSearchResults::class)->sole();
            $this->assertSame($new->id, $job->userId);
            $this->assertSame($connection, $job->chatGptPlanConnection);

            config(['chatgpt_plan.test_emails' => []]);
            $this->assertNull($plan->credentials($new->id, $connection));
            config(['chatgpt_plan.test_emails' => [$newEmail]]);
            IntegrationHelper::setSettings(['ai' => ['enabled' => false]]);
            $this->app->forgetScopedInstances();
            $this->assertNull($plan->credentials($new->id, $connection));
        } finally {
            SettingsHelper::$settings = null;
            Once::flush();
        }
    }

    public function test_oauth_uses_pkce_verifies_the_signed_identity_and_keeps_tokens_private_to_the_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $plan = app(ChatGptPlan::class);
        $baseUrl = config('app.url');
        $this->actingAs($admin)->withSession(['account.auth_version' => (int) $admin->auth_version]);

        $start = $this->get($baseUrl.route('chatgpt-plan.connect', absolute: false))->assertRedirect();
        parse_str((string) parse_url($start->baseResponse->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('dynamic_agent_client', $params['client_id']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertStringContainsString('chatgpt.tokens.use.direct', $params['scope']);

        $this->fakeAuthorization($params['nonce']);
        $callback = $baseUrl.route('chatgpt-plan.callback', absolute: false).'?'.http_build_query([
            'state' => $params['state'], 'code' => 'fixture-code', 'client_id' => 'oaiapp_fixture',
        ]);
        $this->get($callback)->assertRedirect(AppSettingsPage::getUrl(panel: 'admin'));

        $status = $plan->status($admin);
        $this->assertSame(self::MODEL, $status['model']);
        $this->assertSame('plan-owner@example.test', $status['email']);
        $this->assertSame([self::MODEL => 'Test model'], $status['models']);
        $this->assertArrayNotHasKey('access_token', $status);
        $this->assertArrayNotHasKey('id_token', $status);
        $this->assertSame(self::ACCESS_TOKEN, $plan->credentials($admin->id, $status['id'])['access_token']);
        $this->assertNull($plan->credentials($otherAdmin->id, $status['id']));
        $this->assertNull($plan->credentials($admin->id, 'another-registration'));
        $this->assertStringNotContainsString(self::ACCESS_TOKEN, File::get($this->directory.'/'.$admin->id.'.enc'));

        Http::assertSent(fn (Request $request): bool => $request->url() === config('chatgpt_plan.token_url')
            && $request['client_id'] === 'oaiapp_fixture'
            && $request['redirect_uri'] === $params['redirect_uri']
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);

        $this->get($callback)->assertRedirect();
        Http::assertSentCount(3);

        $reconnect = $this->get($baseUrl.route('chatgpt-plan.connect', absolute: false))->assertRedirect();
        parse_str((string) parse_url($reconnect->baseResponse->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertSame('oaiapp_fixture', $params['client_id']);
        $this->assertArrayHasKey('id_token_hint', $params);
        $this->assertArrayNotHasKey('agent_name_hint', $params);
    }

    public function test_expired_access_token_is_renewed_and_disconnect_revokes_the_rotated_token(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = app(ChatGptPlan::class);
        $this->linkPlan($admin);
        $connectionId = $plan->status($admin)['id'];

        $this->travel(61)->minutes();
        Http::fake([config('chatgpt_plan.revoke_url') => Http::response()]);
        $this->assertSame('fixture-renewed-access', $plan->credentials($admin->id, $connectionId)['access_token']);
        $this->assertSame('fixture-renewed-access', $plan->credentials($admin->id, $connectionId)['access_token']);
        $this->assertTrue($plan->disconnect($admin));
        $this->assertNull($plan->credentials($admin->id, $connectionId));
        $this->assertNull($plan->status($admin));

        $refreshes = Http::recorded(fn (Request $request): bool => $request->url() === config('chatgpt_plan.token_url')
            && $request['grant_type'] === 'refresh_token');
        $this->assertCount(1, $refreshes);
        $this->assertSame('fixture-refresh', $refreshes->sole()[0]['refresh_token']);
        Http::assertSent(fn (Request $request): bool => $request->url() === config('chatgpt_plan.revoke_url')
            && $request['token'] === 'fixture-renewed-refresh' && $request['token_type_hint'] === 'refresh_token');
    }

    public function test_denied_plan_scope_does_not_store_a_connection_or_fetch_models(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = app(ChatGptPlan::class);
        [, $transaction] = $plan->begin($admin, $plan->authorizationOrigin().route('chatgpt-plan.callback', absolute: false));
        $this->fakeAuthorization($transaction['nonce'], scope: 'openid profile email');

        try {
            $plan->complete($admin, $transaction, [
                'state' => $transaction['state'], 'code' => 'fixture-code', 'client_id' => 'oaiapp_fixture',
            ]);
            $this->fail('The provider must grant access to the plan.');
        } catch (\RuntimeException) {
            $this->assertNull($plan->status($admin));
            Http::assertSentCount(1);
        }
    }

    public function test_manual_search_rejects_an_accessory_and_adds_only_verified_web_citations(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $plan = app(ChatGptPlan::class);
        $this->linkPlan($admin);

        $accessory = 'https://accessory.example.test/product/mount';
        $verified = 'https://retailer.example.test/product/smartmi';
        $article = 'https://reference.example.test/blog/smartmi';
        $fabricated = 'https://fabricated.example.test/product/smartmi';
        Http::fake([
            config('services.searxng.url').'*' => Http::response(['results' => [
                ['url' => $accessory, 'title' => self::QUERY.' mounting bracket'],
            ]]),
            $accessory => Http::response($this->offer(self::QUERY.' mounting bracket', 35)),
            $verified => Http::response($this->offer(self::QUERY, 359.99)),
            $article => Http::response('<p>Review of a humidifier for 49 zł.</p>'),
            config('chatgpt_plan.resource').'/responses' => fn (Request $request) => isset($request['tools'])
                ? $this->streamResponse($fabricated, [
                    ['type' => 'url_citation', 'url' => $verified, 'title' => self::QUERY],
                    ['type' => 'url_citation', 'url' => $article, 'title' => self::QUERY.' review'],
                ])
                : $this->streamResponse(json_encode([
                    ['id' => 0, 'evidence' => 'mounting bracket'],
                    ['id' => 99, 'evidence' => 'invented candidate'],
                ], JSON_THROW_ON_ERROR)),
        ]);

        $queue = Queue::fake();
        $product = Product::factory()->create(['title' => self::QUERY, 'user_id' => $admin->id]);
        Livewire::test(CreateViaSearchForm::class, ['product' => $product])
            ->fillForm(['keyword' => self::QUERY, 'use_chatgpt_plan' => true])->call('save')->assertHasNoErrors()
            ->assertSet('data.use_chatgpt_plan', false);

        $job = $queue->pushed(CacheSearchResults::class)->sole();
        $this->assertSame($plan->status($admin)['id'], $job->chatGptPlanConnection);
        $job->handle();

        $archive = $product->offerSearches()->sole();
        $this->assertSame([$verified], array_column($archive->offers, 'url'));
        $this->assertSame(359.99, $archive->offers[0]['price']);
        $this->assertSame('PLN', $archive->offers[0]['price_currency']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === $fabricated);
        $requests = Http::recorded(fn (Request $request): bool => $request->url() === config('chatgpt_plan.resource').'/responses');
        $this->assertCount(2, $requests);
        foreach ($requests as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
            $this->assertTrue($request['stream']);
            $this->assertFalse($request['store']);
        }
    }

    public function test_quota_failure_leaves_verified_results_and_does_not_use_an_api_key(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $plan = app(ChatGptPlan::class);
        $this->linkPlan($admin);
        $offer = 'https://retailer.example.test/product/smartmi';

        Http::fake([
            config('services.searxng.url').'*' => Http::response(['results' => [['url' => $offer, 'title' => self::QUERY]]]),
            $offer => Http::response($this->offer(self::QUERY, 360)),
            config('chatgpt_plan.resource').'/responses' => Http::response([], 429),
        ]);
        $product = Product::factory()->create(['title' => self::QUERY, 'user_id' => $admin->id]);

        (new CacheSearchResults(self::QUERY, productId: $product->id, chatGptPlanConnection: $plan->status($admin)['id']))->handle();

        $this->assertSame([$offer], array_column($product->offerSearches()->sole()->offers, 'url'));
        $requests = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/responses'));
        $this->assertCount(1, $requests);
        $this->assertTrue($requests->sole()[0]->hasHeader('Authorization', 'Bearer '.self::ACCESS_TOKEN));
    }

    private function linkPlan(User $admin): void
    {
        $plan = app(ChatGptPlan::class);
        [, $transaction] = $plan->begin($admin, $plan->authorizationOrigin().route('chatgpt-plan.callback', absolute: false));
        $this->fakeAuthorization($transaction['nonce']);
        $plan->complete($admin, $transaction, [
            'state' => $transaction['state'], 'code' => 'fixture-code', 'client_id' => 'oaiapp_fixture',
        ]);
    }

    private function fakeAuthorization(string $nonce, string $scope = 'openid profile email resource.invoke chatgpt.tokens.use.direct'): void
    {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($private)['rsa'];
        $key = ['kty' => 'RSA', 'kid' => 'fixture', 'alg' => 'RS256', 'use' => 'sig',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
        $idToken = JWT::encode([
            'iss' => config('chatgpt_plan.issuer'), 'aud' => 'oaiapp_fixture', 'sub' => 'fixture-owner',
            'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 120, 'email' => 'plan-owner@example.test',
        ], $private, 'RS256', 'fixture');

        Http::fake([
            config('chatgpt_plan.token_url') => fn (Request $request) => Http::response(
                $request['grant_type'] === 'refresh_token'
                    ? ['access_token' => 'fixture-renewed-access', 'refresh_token' => 'fixture-renewed-refresh',
                        'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => $scope]
                    : ['id_token' => $idToken, 'access_token' => self::ACCESS_TOKEN, 'refresh_token' => 'fixture-refresh',
                        'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => $scope],
            ),
            config('chatgpt_plan.jwks_url') => Http::response(['keys' => [$key]]),
            config('chatgpt_plan.resource').'/models' => Http::response(['models' => [
                ['slug' => self::MODEL, 'display_name' => 'Test model', 'visibility' => 'list'],
                ['slug' => 'hidden', 'display_name' => 'Hidden', 'visibility' => 'hide'],
            ]]),
        ]);
    }

    private function streamResponse(string $text, array $annotations = []): PromiseInterface
    {
        $event = [
            'type' => 'response.completed',
            'response' => ['status' => 'completed', 'output' => [[
                'type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => $annotations]],
            ]]],
        ];

        return Http::response('event: response.completed'."\n".'data: '.json_encode($event, JSON_THROW_ON_ERROR)."\n\n");
    }

    private function offer(string $title, float $price): string
    {
        return '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => $title,
            'offers' => ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => 'PLN',
                'availability' => 'https://schema.org/InStock']]).'</script>';
    }
}
