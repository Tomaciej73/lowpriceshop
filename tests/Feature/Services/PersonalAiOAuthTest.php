<?php

namespace Tests\Feature\Services;

use App\Filament\Pages\AppSettingsPage;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Services\Ai\PersonalAiSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PersonalAiOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://cenowiec.example.test']);
        Http::preventStrayRequests();
    }

    public function test_a_verified_user_can_link_gemini_and_bill_only_their_selected_project(): void
    {
        config([
            'personal_ai.oauth.gemini.client_id' => 'fixture-google-client',
            'personal_ai.oauth.gemini.client_secret' => 'fixture-google-secret',
        ]);
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user);
        $settings = ['project_id' => 'my-gemini-project'];
        $start = $this->post($this->oauthUrl('connect', 'gemini'), $settings)->assertRedirect();
        $location = $start->headers->get('Location');
        $this->assertSame('accounts.google.com', parse_url($location, PHP_URL_HOST));
        $this->assertStringNotContainsString('fixture-google-secret', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $parameters);
        $this->assertSame('S256', $parameters['code_challenge_method']);
        $this->assertSame('offline', $parameters['access_type']);

        $this->actingAs($other)->get($this->oauthUrl('callback', 'gemini').'?'.http_build_query([
            'state' => $parameters['state'], 'code' => 'fixture-code',
        ]))->assertRedirect();
        $this->assertFalse($other->aiConnections()->exists());
        Http::assertNothingSent();

        $scope = 'openid email '.config('personal_ai.oauth.gemini.api_scope');
        $catalogUrl = config('personal_ai.providers.gemini.url').'/models';
        $modelUrl = $catalogUrl.'/gemini-fixture';
        Http::fake([
            config('personal_ai.oauth.gemini.token_url') => Http::sequence()
                ->push($this->token('google', $scope))
                ->push(['access_token' => 'google-fresh', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            config('personal_ai.oauth.gemini.user_info_url') => Http::response(['email' => 'google-owner@example.test', 'email_verified' => true]),
            $catalogUrl.'?pageSize=1000' => Http::response(['models' => [
                ['name' => 'models/gemini-fixture', 'displayName' => 'Gemini fixture', 'supportedGenerationMethods' => ['generateContent']],
                ['name' => 'models/embedding-fixture', 'supportedGenerationMethods' => ['embedContent']],
            ]]),
            $modelUrl.':generateContent' => Http::response(['candidates' => [['content' => ['parts' => [
                ['text' => '{"query":"Kiprun Kipcore rozmiar 42"}'],
            ]]]]]),
        ]);

        $this->actingAs($user)->post($this->oauthUrl('connect', 'gemini'), $settings)->assertRedirect();
        $pending = session('personal-ai.oauth.gemini');
        $this->get($this->oauthUrl('callback', 'gemini').'?'.http_build_query([
            'state' => $pending['state'], 'code' => 'fixture-code',
        ]))->assertRedirect();
        $connection = $user->aiConnections()->sole();
        $this->assertSame(['gemini-fixture' => 'Gemini fixture'], $connection->credentials['models']);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $catalogUrl.'?')
            && $request->hasHeader('Authorization', 'Bearer google-access')
            && $request->hasHeader('x-goog-user-project', 'my-gemini-project'));
        $this->assertSame('google-owner@example.test', $connection->credentials['email']);
        $this->assertSame('my-gemini-project', $connection->credentials['project_id']);
        $this->assertNull(app(PersonalAiSearch::class)->active($user->fresh()));
        $this->get(route('filament.admin.pages.personal-ai'))->assertOk()
            ->assertSeeText('Gemini OAuth')->assertSeeText('Gemini fixture')->assertDontSee('google-refresh');

        $this->post($this->oauthUrl('model', 'gemini'), ['model' => 'gemini-fixture'])->assertSessionHasNoErrors();
        $this->post(route('personal-ai.method.save'), ['method' => UserAiConnection::GEMINI_OAUTH])
            ->assertSessionHasNoErrors();
        $connection->refresh();
        $connection->update(['credentials' => array_replace($connection->credentials, ['expires_at' => now()->subSecond()->timestamp])]);

        $result = app(PersonalAiSearch::class)->followUp($user->id, $connection->revision, 'google-run', 'Kiprun Kipcore 42');
        $this->assertSame(['query' => 'Kiprun Kipcore rozmiar 42'], $result);
        Http::assertSent(fn (Request $request): bool => $request->url() === $modelUrl.':generateContent'
            && $request->hasHeader('Authorization', 'Bearer google-fresh') && ! $request->hasHeader('x-goog-api-key')
            && $request->hasHeader('x-goog-user-project', 'my-gemini-project'));
        $this->assertSame('google-refresh', $connection->fresh()->credentials['refresh_token']);
    }

    public function test_a_model_list_failure_keeps_the_authorized_account_and_reports_only_safe_details(): void
    {
        config([
            'personal_ai.oauth.gemini.client_id' => 'fixture-google-client',
            'personal_ai.oauth.gemini.client_secret' => 'fixture-google-secret',
        ]);
        $user = User::factory()->create();
        $this->actingAs($user)->post($this->oauthUrl('connect', 'gemini'), ['project_id' => 'my-gemini-project'])->assertRedirect();
        $pending = session('personal-ai.oauth.gemini');
        Http::fake([
            config('personal_ai.oauth.gemini.token_url') => Http::response($this->token('google', 'openid email '.config('personal_ai.oauth.gemini.api_scope'))),
            config('personal_ai.oauth.gemini.user_info_url') => Http::response(['email' => 'google-owner@example.test', 'email_verified' => true]),
            config('personal_ai.providers.gemini.url').'/models*' => Http::response([
                'error' => ['status' => 'PERMISSION_DENIED', 'message' => 'Bearer google-access'],
            ], 403, ['x-request-id' => 'req_google_fixture']),
        ]);
        $log = Log::spy();

        $this->get($this->oauthUrl('callback', 'gemini').'?'.http_build_query([
            'state' => $pending['state'], 'code' => 'fixture-code',
        ]))->assertRedirect()
            ->assertSessionHas('filament.notifications.0.title', 'Account connected. Could not load the models.');

        $this->assertSame('google-access', $user->aiConnections()->sole()->credentials['access_token']);
        $this->assertNull(app(PersonalAiSearch::class)->active($user->fresh()));
        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($user): bool {
            return $context['stage'] === 'model_list' && $context['actor_id'] === $user->id && $context['http_status'] === 403
                && str_contains($message, 'req_google_fixture') && ! str_contains($message, 'google-access');
        })->once();
    }

    public function test_claude_linked_billing_uses_separate_customer_credentials(): void
    {
        $directory = storage_path('framework/testing/claude-'.Str::uuid());
        File::ensureDirectoryExists($directory);
        File::put($directory.'/assertion', 'fixture-assertion');
        File::put($directory.'/operator', 'fixture-operator');
        config([
            'personal_ai.oauth.claude.client_id' => 'clid_fixture',
            'personal_ai.oauth.claude.assertion_file' => $directory.'/assertion',
            'personal_ai.oauth.claude.operator_token_file' => $directory.'/operator',
        ]);

        try {
            $this->verifyClaudeLink();
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function verifyClaudeLink(): void
    {
        $user = User::factory()->create();
        $base = config('personal_ai.providers.anthropic.url');
        Http::fake([
            $base.'/user_profiles' => Http::response(['id' => 'uprof_fixture'], 201),
            config('personal_ai.oauth.claude.par_url') => Http::response(['request_uri' => 'urn:fixture:par'], 201),
            config('personal_ai.oauth.claude.token_url') => Http::response($this->token('claude', 'workspace:inference') + ['connection_id' => 'ocon_fixture']),
            $base.'/models?limit=1000' => Http::response(['data' => [
                ['id' => 'claude-fixture', 'display_name' => 'Claude fixture'],
                ['id' => 'claude-other-fixture', 'display_name' => 'Other Claude fixture'],
            ]]),
            $base.'/messages' => Http::response(['content' => [['type' => 'text', 'text' => '{"query":"Kiprun Kipcore rozmiar 42"}']]]),
            config('personal_ai.oauth.claude.revoke_url') => Http::response(['revoked_connection_ids' => ['ocon_fixture']]),
        ]);

        $start = $this->actingAs($user)->post($this->oauthUrl('connect', 'claude'))->assertRedirect();
        $location = $start->headers->get('Location');
        $this->assertSame('auth.claude.com', parse_url($location, PHP_URL_HOST));
        $this->assertStringNotContainsString('fixture-assertion', $location);
        $pending = session('personal-ai.oauth.claude');
        $this->get($this->oauthUrl('callback', 'claude').'?'.http_build_query([
            'state' => $pending['state'], 'code' => 'fixture-code', 'iss' => config('personal_ai.oauth.claude.issuer'),
        ]))->assertRedirect();
        $connection = $user->aiConnections()->sole();
        $this->assertSame('ocon_fixture', $connection->credentials['connection_id']);
        $this->assertSame('Other Claude fixture', $connection->credentials['models']['claude-other-fixture']);
        $this->assertNull(app(PersonalAiSearch::class)->active($user->fresh()));
        $this->post($this->oauthUrl('model', 'claude'), ['model' => 'claude-other-fixture'])->assertSessionHasNoErrors();
        $this->post(route('personal-ai.method.save'), ['method' => UserAiConnection::CLAUDE_OAUTH])->assertSessionHasNoErrors();
        $this->assertNotSame($connection->revision, $connection->fresh()->revision);

        $result = app(PersonalAiSearch::class)->followUp($user->id, $connection->fresh()->revision, 'claude-run', 'Kiprun Kipcore 42');
        $this->assertSame(['query' => 'Kiprun Kipcore rozmiar 42'], $result);
        Http::assertSent(fn (Request $request): bool => $request->url() === $base.'/user_profiles'
            && $request->hasHeader('Authorization', 'Bearer fixture-operator'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $base.'/models?')
            && $request->hasHeader('Authorization', 'Bearer claude-access'));
        Http::assertSent(fn (Request $request): bool => $request->url() === config('personal_ai.oauth.claude.par_url')
            && $request['client_assertion'] === 'fixture-assertion' && $request['user_profile_id'] === 'uprof_fixture'
            && $request['scope'] === 'billing:attribution offline_access');
        Http::assertSent(fn (Request $request): bool => $request->url() === $base.'/messages'
            && $request->hasHeader('Authorization', 'Bearer claude-access') && ! $request->hasHeader('x-api-key')
            && $request['model'] === 'claude-other-fixture' && ! isset($request['billing_policy']));

        $this->delete($this->oauthUrl('disconnect', 'claude'))->assertRedirect();
        $this->assertSame(UserAiConnection::OFF, $user->fresh()->personal_ai_method);
        $this->assertSame(['profile_id' => 'uprof_fixture', 'client_id' => 'clid_fixture'], $connection->fresh()->credentials);
        Http::assertSent(fn (Request $request): bool => $request->url() === config('personal_ai.oauth.claude.revoke_url')
            && $request['connection_id'] === 'ocon_fixture');
    }

    public function test_choice_and_admin_switch_stop_an_already_queued_api_key_request(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $key = $user->aiConnections()->create([
            'kind' => UserAiConnection::API_KEY, 'revision' => (string) Str::uuid(),
            'credentials' => ['provider' => 'openai', 'model' => 'fixture', 'api_key' => 'fixture-key', 'use_in_search' => true],
        ]);
        $search = app(PersonalAiSearch::class);
        $this->assertSame($key->revision, $search->active($user)->revision);
        $this->actingAs($user)->post(route('personal-ai.method.save'), ['method' => UserAiConnection::OFF])->assertSessionHasNoErrors();
        $this->assertSame([], $search->followUp($user->id, $key->revision, 'off', 'Kiprun Kipcore 42'));

        $this->post(route('personal-ai.method.save'), ['method' => UserAiConnection::API_KEY])->assertSessionHasNoErrors();
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(AppSettingsPage::class)
            ->assertFormSet(['personal_ai_api_allowed' => true])
            ->fillForm(['personal_ai_api_allowed' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([], $search->followUp($user->id, $key->revision, 'admin-off', 'Kiprun Kipcore 42'));
        $this->assertTrue($key->fresh()->exists);
        Http::assertNothingSent();
    }

    private function oauthUrl(string $action, string $provider): string
    {
        return config('app.url').route('personal-ai.oauth.'.$action, $provider, absolute: false);
    }

    private function token(string $name, string $scope): array
    {
        return [
            'access_token' => $name.'-access',
            'refresh_token' => $name.'-refresh',
            'expires_in' => 3600,
            'scope' => $scope,
            'token_type' => 'Bearer',
        ];
    }
}
