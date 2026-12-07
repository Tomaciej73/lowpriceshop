<?php

namespace Tests\Feature\Services;

use App\Enums\Role;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\ChatGptPlanTransfer;
use App\Services\Ai\PersonalAiSearch;
use App\Services\SearchService;
use App\Support\ApplicationOrigin;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as ServerRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChatGptPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'http://127.0.0.1:8080',
            'chatgpt_plan.enabled' => true,
            'chatgpt_plan.bind_host' => '127.0.0.1',
            'chatgpt_plan.loopback_url' => 'http://127.0.0.1:8080',
            'chatgpt_plan.host_id_file' => storage_path('framework/testing/chatgpt-'.Str::uuid().'/host-id'),
        ]);
        Http::preventStrayRequests();
    }

    public function test_only_verified_administrators_can_start_sign_in_on_the_loopback_origin(): void
    {
        $path = route('personal-ai.plan.connect', absolute: false);
        $loopback = config('chatgpt_plan.loopback_url').$path;
        $this->actingAs(User::factory()->create())->post($loopback)->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())
            ->post('https://public.example.test'.$path)->assertForbidden();

        $response = $this->post($loopback)->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertSame('auth.openai.com', parse_url($url, PHP_URL_HOST));
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('dynamic_agent_client', $params['client_id']);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertStringContainsString('chatgpt.tokens.use.direct', $params['scope']);
        $this->assertSame(config('chatgpt_plan.loopback_url').route('personal-ai.plan.callback', absolute: false), $params['redirect_uri']);
        Http::assertNothingSent();
    }

    public function test_a_default_local_installation_offers_sign_in_without_client_settings(): void
    {
        $local = 'http://127.0.0.1:8080';
        $alias = 'http://localhost:8080';
        config(['app.url' => $alias, 'chatgpt_plan.enabled' => null, 'chatgpt_plan.loopback_url' => null]);
        $page = route('filament.admin.pages.personal-ai', absolute: false);
        $this->actingAs(User::factory()->admin()->create());

        $this->get($alias.$page)->assertOk()->assertSeeText('Open local ChatGPT sign-in')
            ->assertSee($local.$page.'#chatgpt-plan')->assertDontSee('data-oai-siwc-button');
        $this->get($local.$page)->assertOk()->assertSee('data-oai-siwc-button')
            ->assertSeeTextInOrder(['Continue with ChatGPT', 'AI for product searches']);

        $start = $local.route('personal-ai.plan.connect', absolute: false);
        $response = $this->post($start)->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('dynamic_agent_client', $parameters['client_id']);
        $this->assertSame($local.route('personal-ai.plan.callback', absolute: false), $parameters['redirect_uri']);

        config(['chatgpt_plan.enabled' => false]);
        $this->get($local.$page)->assertOk()->assertDontSee('data-oai-siwc-button');
        $this->post($start)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_local_loopback_sign_in_preserves_the_browser_host_on_the_configured_port(): void
    {
        config(['app.url' => 'http://localhost:8765']);
        URL::setRequest(ServerRequest::create('http://127.0.0.1:8765/panel/personal-ai'));
        ApplicationOrigin::apply();
        $this->assertSame('http://127.0.0.1:8765/panel/personal-ai', url('/panel/personal-ai'));
        $this->assertSame('http://localhost:8765', config('app.url'));

        URL::setRequest(ServerRequest::create('http://127.0.0.1:8766/panel/personal-ai'));
        ApplicationOrigin::apply();
        $this->assertSame('http://localhost:8765/panel/personal-ai', url('/panel/personal-ai'));
    }

    public function test_oauth_callback_checks_state_identity_and_permission_before_saving_the_connection(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $local = config('chatgpt_plan.loopback_url');
        $connect = $local.route('personal-ai.plan.connect', absolute: false);
        $callback = $local.route('personal-ai.plan.callback', absolute: false);
        $this->post($connect)->assertRedirect();

        $this->get($callback.'?code=fixture&state=wrong&client_id=oaiapp_fixture')->assertRedirect();
        $this->assertFalse($admin->aiConnections()->exists());
        Http::assertNothingSent();

        $this->post($connect)->assertRedirect();
        $pending = session('chatgpt-plan.authorization');
        $this->fakeAuthorization($pending['nonce']);
        $callbackQuery = '?'.http_build_query(['code' => 'fixture', 'state' => $pending['state'], 'client_id' => 'oaiapp_fixture']);
        $this->get($callback.$callbackQuery)->assertRedirect();

        $saved = $admin->aiConnections()->sole();
        $this->assertSame('openai-owner@example.test', $saved->credentials['email']);
        $this->assertSame(['fixture-model' => 'Fixture model'], $saved->credentials['models']);
        $this->assertFalse($saved->credentials['use_in_search']);
        $this->assertNull(session('chatgpt-plan.authorization'));
    }

    public function test_opening_the_redirect_url_directly_returns_the_user_to_my_ai(): void
    {
        config(['app.url' => 'https://cenowiec.example.test', 'chatgpt_plan.hosted_client_id' => null]);
        $user = User::factory()->create();
        $origin = config('app.url');
        $callback = $origin.route('personal-ai.plan.callback', absolute: false);

        $page = route('filament.admin.pages.personal-ai', absolute: false);
        $this->actingAs($user)->get($callback)->assertRedirect()->assertHeader('Location', $page.'#chatgpt-plan')
            ->assertSessionHas('filament.notifications.0.title', 'Start the connection in My AI by selecting Continue with ChatGPT.');
        $this->assertFalse($user->aiConnections()->exists());
        Http::assertNothingSent();
    }

    #[DataProvider('hostedClientAuthentication')]
    public function test_a_verified_user_can_choose_the_registered_hosted_chatgpt_connection(string $authentication): void
    {
        config([
            'app.url' => 'https://cenowiec.example.test',
            'chatgpt_plan.hosted_client_id' => 'oaiapp_legacy_fixture',
            'chatgpt_plan.hosted_client_secret' => 'legacy-fixture-secret',
        ]);
        $this->actingAs(User::factory()->admin()->create())->post(route('ai-oauth.save', 'chatgpt'), [
            'enabled' => '1', 'client_id' => 'oaiapp_fixture', 'client_authentication' => $authentication,
            'client_secret' => $authentication === 'none' ? '' : 'fixture-secret',
        ])->assertSessionHasNoErrors();
        $user = User::factory()->create();
        $this->actingAs($user);
        $origin = config('app.url');
        $page = route('filament.admin.pages.personal-ai', absolute: false);
        $this->get($origin.$page)->assertOk()
            ->assertSeeText('Continue with ChatGPT')->assertDontSeeText('Generate public key');
        $this->post($origin.route('personal-ai.plan.transfer.key', absolute: false))->assertForbidden();
        $response = $this->post($origin.route('personal-ai.plan.connect', absolute: false))->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('oaiapp_fixture', $parameters['client_id']);
        $this->assertArrayNotHasKey('ext_agent_host_id', $parameters);
        $this->assertArrayNotHasKey('client_secret', $parameters);
        $this->assertStringContainsString('chatgpt.tokens.use.direct', $parameters['scope']);
        $pending = session('chatgpt-plan.authorization');
        $this->fakeAuthorization($pending['nonce']);
        $this->get($origin.route('personal-ai.plan.callback', absolute: false).'?'.http_build_query([
            'state' => $pending['state'], 'code' => 'fixture-code',
        ]))->assertRedirect()->assertHeader('Location', $page.'#chatgpt-plan');
        $this->assertSame('hosted', $user->aiConnections()->sole()->credentials['mode']);
        $this->assertSame(UserAiConnection::OFF, app(PersonalAiSearch::class)->selectedMethod($user->fresh()));
        $this->get($origin.$page)->assertOk()->assertSeeText('Use for product searches')->assertSeeText('Test ChatGPT');
        $this->post(route('personal-ai.method.save'), ['method' => UserAiConnection::CHATGPT_PLAN])->assertSessionHasNoErrors();
        $this->assertSame(UserAiConnection::CHATGPT_PLAN, app(PersonalAiSearch::class)->active($user->fresh())->kind);
        Http::assertSent(fn (Request $request): bool => $request->url() === config('chatgpt_plan.token_url')
            && match ($authentication) {
                'client_secret_basic' => $request->hasHeader('Authorization', 'Basic '.base64_encode('oaiapp_fixture:fixture-secret'))
                    && ! isset($request['client_secret']),
                'client_secret_post' => ! $request->hasHeader('Authorization') && $request['client_secret'] === 'fixture-secret',
                'none' => ! $request->hasHeader('Authorization') && ! isset($request['client_secret']),
                default => false,
            });
    }

    public static function hostedClientAuthentication(): array
    {
        return [
            'Basic authentication' => ['client_secret_basic'],
            'form authentication' => ['client_secret_post'],
            'public client' => ['none'],
        ];
    }

    public function test_oauth_callback_does_not_store_a_plan_without_granted_usage_permission(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $local = config('chatgpt_plan.loopback_url');
        $this->post($local.route('personal-ai.plan.connect', absolute: false))->assertRedirect();
        $pending = session('chatgpt-plan.authorization');
        $this->fakeAuthorization($pending['nonce'], 'openid profile email');

        $query = http_build_query(['code' => 'fixture', 'state' => $pending['state'], 'client_id' => 'oaiapp_fixture']);
        $this->get($local.route('personal-ai.plan.callback', absolute: false).'?'.$query)->assertRedirect();
        $this->assertFalse($admin->aiConnections()->exists());
        Http::assertSentCount(1);
    }

    public function test_plan_refresh_rotates_credentials_once_before_using_the_new_access_token(): void
    {
        $admin = User::factory()->admin()->create();
        $connection = $this->planConnection($admin);
        $connection->update(['credentials' => array_replace($connection->credentials, ['expires_at' => now()->subSecond()->timestamp])]);
        Http::fake([
            config('chatgpt_plan.token_url') => Http::response([
                'access_token' => 'fixture-next-access', 'refresh_token' => 'fixture-next-refresh',
                'token_type' => 'Bearer', 'expires_in' => 3600,
            ]),
        ]);

        $plan = app(ChatGptPlan::class);
        $this->assertSame('fixture-next-access', $plan->access($admin, $connection->revision)['access_token']);
        $this->assertSame('fixture-next-access', $plan->access($admin, $connection->revision)['access_token']);
        $this->assertSame('fixture-next-refresh', $connection->fresh()->credentials['refresh_token']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] === 'fixture-plan-refresh');
    }

    public function test_private_plan_web_search_is_admin_only_and_uses_the_supported_streaming_contract(): void
    {
        $admin = User::factory()->admin()->create();
        $connection = $this->planConnection($admin);
        $service = app(PersonalAiSearch::class);
        $source = ['url' => 'https://store.example.test/p/42', 'title' => 'Kiprun Kipcore rozmiar 42'];
        Http::fake([
            config('chatgpt_plan.resource').'/responses' => Http::response($this->webSearchStream([$source])),
        ]);

        $regular = User::factory()->create();
        $this->assertSame([], $service->followUp($regular->id, $connection->revision, 'regular', 'Kiprun Kipcore 42'));
        $this->assertSame(['sources' => [$source]], $service->followUp($admin->id, $connection->revision, 'admin', 'Kiprun Kipcore 42'));
        $this->assertSame(['sources' => [$source]], $service->followUp($admin->id, $connection->revision, 'admin', 'Kiprun Kipcore 42'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer fixture-plan-access')
            && $request['store'] === false && $request['stream'] === true && ! isset($request['max_output_tokens'])
            && $request['tools'] === [['type' => 'web_search']] && $request['tool_choice'] === 'required');

        $admin->forceFill(['role' => Role::User])->save();
        $this->assertSame([], $service->followUp($admin->id, $connection->revision, 'demoted', 'Kiprun Kipcore 42'));
        Http::assertSentCount(1);
    }

    public function test_manual_search_runs_chatgpt_after_backup_search_and_verifies_only_cited_links(): void
    {
        $admin = User::factory()->admin()->create(['search_preferences' => ['countries' => ['PL'], 'language' => 'pl-PL']]);
        $this->planConnection($admin);
        $this->actingAs($admin);
        config([
            'services.discovery.enabled' => false,
            'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search',
            'services.search_fallback.order' => 'brave',
            'services.brave.base_url' => 'https://brave.example.test',
            'services.brave.api_key' => 'fixture-brave-key',
            'services.brave.monthly_limit' => 10,
        ]);
        $title = 'Smartmi Humidifier 3 Lite';
        $product = Product::factory()->create(['title' => $title, 'user_id' => $admin->id]);
        $verified = 'https://shop.example.test/p/smartmi';
        $blocked = 'https://blocked.example.test/p/smartmi';
        $gpt = config('chatgpt_plan.resource').'/responses';
        Http::fake([
            'searx.example.test/*' => Http::response(['results' => []]),
            'brave.example.test/*' => Http::response(['web' => ['results' => []]]),
            $gpt => Http::response($this->webSearchStream([
                ['url' => $verified, 'title' => $title], ['url' => $blocked, 'title' => $title],
            ], 'Also check https://uncited.example.test/p/smartmi for 1 PLN.')),
            $verified => Http::response('<script type="application/ld+json">'.json_encode([
                '@type' => 'Product', 'name' => $title, 'offers' => [
                    '@type' => 'Offer', 'price' => 375, 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock',
                ],
            ]).'</script>'),
            $blocked => Http::response('', 403),
        ]);

        (new CacheSearchResults($title, productId: $product->id))->handle();

        $requests = Http::recorded()->pluck('0')->map(fn (Request $request): string => parse_url($request->url(), PHP_URL_HOST));
        $this->assertSame(['searx.example.test', 'brave.example.test', 'api.openai.com'], $requests->take(3)->all());
        Http::assertSent(fn (Request $request): bool => $request->url() === $gpt
            && json_decode($request['input'][0]['content'], true)['markets'] === ['PL']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'uncited.example.test'));
        $search = SearchService::new($title)->forUser($admin->id)->forAdditionalStores($product);
        $this->assertSame([$verified], $search->getCachedResultUrls());
        $this->assertSame([$blocked], array_column($search->getCachedLeads(), 'url'));
        $this->assertEquals(375, $product->offerSearches()->sole()->offers[0]['price']);
    }

    public function test_plan_model_test_reports_web_search_denial_without_using_an_api_key(): void
    {
        $admin = User::factory()->admin()->create();
        $this->planConnection($admin);
        Http::fake([config('chatgpt_plan.resource').'/responses' => Http::response([
            'error' => ['code' => 'subscription_sharing_unsupported_capability', 'param' => 'tools'],
        ], 400)]);
        $this->actingAs($admin)->post(route('personal-ai.method.test'), ['method' => UserAiConnection::CHATGPT_PLAN])
            ->assertRedirect()->assertSessionHas('filament.notifications.0.title', 'Connection failed')
            ->assertSessionHas('filament.notifications.0.body', 'Web search is unavailable for this ChatGPT model or account. Choose a model with web search and test again.');
        Http::assertSentCount(1);
    }

    public function test_a_plan_usage_limit_pauses_requests_without_using_a_paid_key(): void
    {
        $admin = User::factory()->admin()->create();
        $connection = $this->planConnection($admin);
        $admin->aiConnections()->create([
            'kind' => UserAiConnection::API_KEY, 'revision' => (string) Str::uuid(),
            'credentials' => ['provider' => 'openai', 'model' => 'fixture-api-model', 'api_key' => 'fixture-api-key', 'use_in_search' => true],
        ]);
        Http::fake([
            config('chatgpt_plan.resource').'/responses' => Http::response('data: '.json_encode([
                'type' => 'response.failed',
                'response' => ['error' => ['code' => 'subscription_sharing_usage_limit_exceeded']],
            ])."\n\n"),
        ]);

        $search = app(PersonalAiSearch::class);
        $this->assertSame(['web_search_failed' => true], $search->followUp($admin->id, $connection->revision, 'limit', 'Kiprun Kipcore 42'));
        $this->assertTrue($connection->fresh()->credentials['limit_reached']);
        $this->assertSame($connection->id, $search->active($admin)->id);
        $this->assertSame(['web_search_failed' => true], $search->followUp($admin->id, $connection->revision, 'paused', 'Kiprun Kipcore 42'));
        Http::assertSentCount(1);
    }

    public function test_transfer_export_seals_credentials_and_disables_usage_on_the_sending_installation(): void
    {
        $admin = User::factory()->admin()->create();
        $connection = $this->planConnection($admin);
        $admin->forceFill(['personal_ai_method' => UserAiConnection::CHATGPT_PLAN])->save();
        $recipient = sodium_crypto_box_keypair();

        $this->assertSame(0, Artisan::call('cenowiec:chatgpt-plan', [
            'operation' => 'export',
            '--recipient' => base64_encode(sodium_crypto_box_publickey($recipient)),
        ]));
        $encrypted = trim(Artisan::output());
        $this->assertStringNotContainsString('fixture-plan-access', $encrypted);
        $bundle = json_decode(sodium_crypto_box_seal_open(base64_decode($encrypted), $recipient), true);
        $this->assertSame('fixture-plan-access', $bundle['access_token']);
        $this->assertFalse($connection->fresh()->credentials['use_in_search']);
        $this->assertSame(UserAiConnection::OFF, $admin->fresh()->personal_ai_method);
        $this->assertNotSame($connection->revision, $connection->fresh()->revision);
        $plan = app(ChatGptPlan::class);
        $this->assertNull($plan->connection($admin));
        $this->artisan('cenowiec:chatgpt-plan', [
            'operation' => 'export', '--recipient' => base64_encode(sodium_crypto_box_publickey($recipient)),
        ])->assertSuccessful();
        $this->assertTrue($plan->disconnect($admin));
        Http::assertNothingSent();
    }

    public function test_administrators_can_transfer_a_local_plan_in_the_browser_with_a_user_scoped_key(): void
    {
        $receiver = User::factory()->admin()->create();
        $sender = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $server = config('app.url');
        $page = $server.route('filament.admin.pages.personal-ai', absolute: false);
        $keyRoute = $server.route('personal-ai.plan.transfer.key', absolute: false);
        $importRoute = $server.route('personal-ai.plan.transfer.import', absolute: false);
        $exportRoute = config('chatgpt_plan.loopback_url').route('personal-ai.plan.transfer.export', absolute: false);

        $this->actingAs($receiver)->get($page)->assertOk()->assertSeeText('Generate public key');
        $this->post($keyRoute)->assertRedirect();
        $transfer = app(ChatGptPlanTransfer::class);
        $recipient = $transfer->existingPublicKey($receiver);
        $this->assertNotNull($recipient);
        $receiverKey = $receiver->aiConnections()->sole();
        $this->get($page)->assertOk()->assertSee($recipient)->assertDontSee($receiverKey->credentials['keypair']);

        $this->actingAs($other)->post($keyRoute)->assertRedirect();
        $this->assertNotSame($recipient, $transfer->existingPublicKey($other));
        $signedIdentity = $this->fakeAuthorization('transfer-nonce');
        $source = $this->planConnection($sender);
        $source->update(['credentials' => array_replace($source->credentials, ['id_token' => $signedIdentity])]);
        $sender->forceFill(['personal_ai_method' => UserAiConnection::CHATGPT_PLAN])->save();
        $this->actingAs($sender);
        $package = $this->post($exportRoute, ['recipient_key' => $recipient])
            ->assertDownload('cenowiec-chatgpt.txt')->streamedContent();
        $this->assertStringNotContainsString('fixture-plan-access', $package);
        $this->assertSame(UserAiConnection::OFF, $sender->fresh()->personal_ai_method);

        $this->actingAs($other)->post($importRoute, ['transfer_file' => UploadedFile::fake()->createWithContent('transfer.txt', $package)])
            ->assertRedirect();
        $this->assertFalse($other->aiConnections()->where('kind', UserAiConnection::CHATGPT_PLAN)->exists());
        Http::assertNothingSent();

        $this->actingAs($receiver)->post($importRoute, ['transfer_file' => UploadedFile::fake()->createWithContent('transfer.txt', $package)])
            ->assertRedirect();
        $this->assertSame('fixture-owner', $receiver->aiConnections()->sole()->credentials['subject']);
        $this->assertNull($transfer->existingPublicKey($receiver));

        $this->post($importRoute, ['transfer_file' => UploadedFile::fake()->createWithContent('transfer.txt', $package)])->assertRedirect();
        Http::assertSentCount(2);
    }

    public function test_public_installation_cannot_import_or_use_a_private_plan_even_if_the_switch_is_enabled(): void
    {
        $origin = 'https://public.example.test';
        config(['app.url' => $origin, 'chatgpt_plan.hosted_client_id' => null]);
        $admin = User::factory()->admin()->create();
        $this->planConnection($admin);
        $this->actingAs($admin);

        $this->get($origin.route('filament.admin.pages.personal-ai', absolute: false))->assertOk()->assertDontSeeText('Generate public key');
        $this->post($origin.route('personal-ai.plan.transfer.key', absolute: false))->assertForbidden();
        $this->post($origin.route('personal-ai.plan.transfer.import', absolute: false))->assertForbidden();
        $this->post(config('chatgpt_plan.loopback_url').route('personal-ai.plan.connect', absolute: false))->assertForbidden();
        $this->artisan('cenowiec:chatgpt-plan', ['operation' => 'public-key'])->assertFailed();
        $this->assertNull(app(ChatGptPlan::class)->connection($admin));
        Http::assertNothingSent();
    }

    public function test_import_revalidates_the_account_and_catalog_without_enabling_paid_usage(): void
    {
        $admin = User::factory()->admin()->create();
        $path = config('chatgpt_plan.host_id_file');
        $recipientHost = 'urn:uuid:'.Str::uuid();
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $recipientHost);
        $token = $this->fakeAuthorization('transfer-nonce');
        app(ChatGptPlan::class)->import($admin, [
            'client_id' => 'oaiapp_fixture', 'id_token' => $token,
            'access_token' => 'fixture-plan-access', 'refresh_token' => 'fixture-plan-refresh',
            'expires_at' => now()->addHour()->timestamp, 'scope' => 'resource.invoke chatgpt.tokens.use.direct',
        ]);

        $connection = $admin->aiConnections()->sole();
        $this->assertSame('fixture-owner', $connection->credentials['subject']);
        $this->assertSame('fixture-model', $connection->credentials['model']);
        $this->assertFalse($connection->credentials['use_in_search']);
        $this->assertSame($recipientHost, file_get_contents($path));
        Http::assertSentCount(2);
    }

    private function fakeAuthorization(string $nonce, string $scope = 'openid profile email resource.invoke chatgpt.tokens.use.direct'): string
    {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $rsa = openssl_pkey_get_details($private)['rsa'];
        $jwk = ['kty' => 'RSA', 'kid' => 'fixture', 'alg' => 'RS256', 'use' => 'sig',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
        $idToken = JWT::encode([
            'iss' => config('chatgpt_plan.issuer'), 'aud' => 'oaiapp_fixture', 'sub' => 'fixture-owner',
            'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 120, 'email' => 'openai-owner@example.test',
        ], $private, 'RS256', 'fixture');

        Http::fake([
            config('chatgpt_plan.token_url') => Http::response([
                'access_token' => 'fixture-plan-access', 'refresh_token' => 'fixture-plan-refresh',
                'id_token' => $idToken, 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => $scope,
            ]),
            config('chatgpt_plan.jwks_url') => Http::response(['keys' => [$jwk]]),
            config('chatgpt_plan.resource').'/models' => Http::response(['models' => [
                ['slug' => 'fixture-model', 'display_name' => 'Fixture model', 'visibility' => 'list'],
                ['slug' => 'fixture-hidden', 'display_name' => 'Hidden', 'visibility' => 'hide'],
            ]]),
        ]);

        return $idToken;
    }

    private function webSearchStream(array $citations, string $text = ''): string
    {
        return 'data: '.json_encode(['type' => 'response.completed', 'response' => ['output' => [
            ['type' => 'web_search_call', 'status' => 'completed'],
            ['type' => 'message', 'content' => [[
                'type' => 'output_text', 'text' => $text,
                'annotations' => array_map(fn (array $source): array => ['type' => 'url_citation'] + $source, $citations),
            ]]],
        ]]], JSON_THROW_ON_ERROR)."\n\n";
    }

    private function planConnection(User $admin): UserAiConnection
    {
        return $admin->aiConnections()->create([
            'kind' => UserAiConnection::CHATGPT_PLAN, 'revision' => (string) Str::uuid(),
            'credentials' => [
                'access_token' => 'fixture-plan-access', 'model' => 'fixture-model',
                'client_id' => 'oaiapp_fixture', 'id_token' => 'fixture-id-token',
                'refresh_token' => 'fixture-plan-refresh', 'expires_at' => now()->addHour()->timestamp,
                'scope' => 'resource.invoke chatgpt.tokens.use.direct',
                'use_in_search' => true,
            ],
        ]);
    }
}
