<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\AiOAuthSettingsPage;
use App\Models\User;
use App\Services\Ai\AiOAuthConfiguration;
use App\Services\Ai\ChatGptPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AiOAuthSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_saves_gemini_oauth_and_the_saved_client_is_used_for_user_sign_in(): void
    {
        config([
            'app.url' => 'https://cenowiec.example.test',
            'personal_ai.oauth.gemini.client_id' => 'legacy-client-fixture',
            'personal_ai.oauth.gemini.client_secret' => 'legacy-secret-fixture',
        ]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $page = AiOAuthSettingsPage::getUrl(panel: 'admin');
        $save = route('ai-oauth.save', 'gemini');
        $this->get($page)->assertOk()->assertSee('legacy-client-fixture')->assertDontSee('legacy-secret-fixture');

        $this->post($save, [
            'enabled' => '1', 'client_id' => 'invalid client', 'client_secret' => 'rejected-secret-fixture',
        ])->assertSessionHasErrors('client_id', errorBag: 'gemini');
        $this->assertNull(session()->getOldInput('client_secret'));

        $this->post($save, [
            'enabled' => '1', 'client_id' => 'legacy-client-fixture', 'client_secret' => '',
        ])->assertSessionHasNoErrors();
        config(['personal_ai.oauth.gemini.client_secret' => null]);
        $this->assertSame('legacy-secret-fixture', app(AiOAuthConfiguration::class)->get('gemini')['client_secret']);

        $this->post($save, [
            'enabled' => '1', 'client_id' => 'panel-client-fixture', 'client_secret' => 'panel-secret-fixture',
        ])->assertSessionHasNoErrors();
        $this->post($save, [
            'enabled' => '1', 'client_id' => 'panel-client-fixture', 'client_secret' => '',
        ])->assertSessionHasNoErrors();

        $saved = app(AiOAuthConfiguration::class)->get('gemini');
        $this->assertSame('panel-client-fixture', $saved['client_id']);
        $this->assertSame('panel-secret-fixture', $saved['client_secret']);
        $payload = DB::table('settings')->where('group', 'ai_oauth')->where('name', 'connections')->value('payload');
        $this->assertStringNotContainsString('panel-secret-fixture', $payload);
        $this->get($page)->assertOk()->assertSee('panel-client-fixture')->assertDontSee('panel-secret-fixture');

        Http::preventStrayRequests();
        Http::fake([
            $saved['discovery_url'] => Http::response([
                'authorization_endpoint' => $saved['authorize_url'], 'token_endpoint' => $saved['token_url'],
            ]),
        ]);
        $this->post(route('ai-oauth.test', 'gemini'))->assertRedirect();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $saved['discovery_url']
            && ! $request->hasHeader('Authorization'));

        $user = User::factory()->create();
        $connect = config('app.url').route('personal-ai.oauth.connect', 'gemini', absolute: false);
        $response = $this->actingAs($user)->post($connect, ['project_id' => 'sample-project', 'model' => 'gemini-fixture'])->assertRedirect();
        $this->assertStringContainsString('client_id=panel-client-fixture', $response->headers->get('Location'));
        $this->assertStringNotContainsString('panel-secret-fixture', $response->headers->get('Location'));
        $this->actingAs($admin)->post($save, ['enabled' => '0', 'client_id' => 'panel-client-fixture'])->assertRedirect();
        $this->actingAs($user)->post($connect, ['project_id' => 'sample-project', 'model' => 'gemini-fixture'])->assertForbidden();
    }

    public function test_admin_can_override_legacy_local_chatgpt_configuration_from_the_panel(): void
    {
        config([
            'chatgpt_plan.enabled' => true,
            'chatgpt_plan.bind_host' => '127.0.0.1',
            'chatgpt_plan.loopback_url' => 'http://127.0.0.1:8080',
        ]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $save = route('ai-oauth.save', 'local');
        $this->post($save, ['enabled' => '1', 'loopback_url' => 'http://127.0.0.1:9090'])->assertSessionHasNoErrors();
        $plan = app(ChatGptPlan::class);
        $this->assertSame('http://127.0.0.1:9090', $plan->authorizationOrigin());
        $this->assertTrue($plan->allowsLocal($admin));

        $this->post($save, ['enabled' => '0', 'loopback_url' => 'http://127.0.0.1:9090'])->assertSessionHasNoErrors();
        $this->assertFalse($plan->allowsLocal($admin));
    }

    public function test_oauth_discovery_failure_notifies_the_admin_and_logs_the_provider_status(): void
    {
        config([
            'app.url' => 'https://cenowiec.example.test',
            'personal_ai.oauth.gemini.client_id' => 'fixture-client',
            'personal_ai.oauth.gemini.client_secret' => 'fixture-secret',
        ]);
        $admin = User::factory()->admin()->create();
        Http::preventStrayRequests();
        Http::fake([config('personal_ai.oauth.gemini.discovery_url') => Http::response([], 503, ['x-request-id' => 'req_fixture_discovery'])]);
        $log = Log::spy();

        $this->actingAs($admin)->post(route('ai-oauth.test', 'gemini'))->assertRedirect()
            ->assertSessionHas('filament.notifications.0.title', 'OAuth configuration check failed');
        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($admin): bool {
            return $context['stage'] === 'oauth_discovery' && $context['actor_id'] === $admin->id && $context['mode'] === 'oauth_admin'
                && str_contains($message, 'HTTP 503') && str_contains($message, 'req_fixture_discovery');
        })->once();
    }

    public function test_chatgpt_settings_show_the_registered_address_and_reject_an_invalid_client_id(): void
    {
        config(['app.url' => 'https://cenowiec.example.test', 'chatgpt_plan.hosted_client_id' => null]);
        $callback = config('app.url').route('personal-ai.plan.callback', absolute: false);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(AiOAuthSettingsPage::getUrl(panel: 'admin'))->assertOk()
            ->assertSee($callback)->assertSeeText('Copy redirect URL')->assertSee(config('chatgpt_plan.client_registration_url'));

        $this->post(route('ai-oauth.save', 'chatgpt'), [
            'enabled' => '1', 'client_id' => 'invalid-client', 'client_authentication' => 'none',
        ])->assertSessionHasErrors(['client_id' => 'Enter the oaiapp_ client ID issued by OpenAI for this application.'], errorBag: 'chatgpt');
        $this->assertNull(app(ChatGptPlan::class)->hostedOrigin());
    }

    public function test_admin_can_start_chatgpt_sign_in_from_the_settings_once_a_client_is_saved(): void
    {
        $origin = 'https://cenowiec.example.test';
        config(['app.url' => $origin, 'chatgpt_plan.hosted_client_id' => null]);
        $page = $origin.AiOAuthSettingsPage::getUrl(isAbsolute: false, panel: 'admin');
        $this->actingAs(User::factory()->admin()->create());

        $this->get($page)->assertOk()->assertSeeText('Request access from OpenAI')->assertDontSee('data-oai-siwc-button');

        $this->post(route('ai-oauth.save', 'chatgpt'), [
            'enabled' => '1', 'client_id' => 'oaiapp_fixture', 'client_authentication' => 'client_secret_basic',
            'client_secret' => 'fixture-secret',
        ])->assertSessionHasNoErrors();

        $this->get($page)->assertOk()->assertSeeText('Continue with ChatGPT')->assertSee('data-oai-siwc-button')
            ->assertDontSeeText('Request access from OpenAI')->assertDontSee('fixture-secret');
    }

    public function test_claude_panel_tokens_are_used_for_the_operator_check_without_being_displayed(): void
    {
        config(['app.url' => 'https://cenowiec.example.test']);
        $this->actingAs(User::factory()->admin()->create());
        $this->post(route('ai-oauth.save', 'claude'), [
            'enabled' => '1', 'client_id' => 'clid_fixture', 'credential_source' => 'panel',
            'client_assertion' => 'assertion-fixture', 'operator_token' => 'operator-fixture',
        ])->assertSessionHasNoErrors();
        $this->get(AiOAuthSettingsPage::getUrl(panel: 'admin'))->assertOk()
            ->assertDontSee('assertion-fixture')->assertDontSee('operator-fixture');

        $endpoint = config('personal_ai.providers.anthropic.url').'/models';
        Http::preventStrayRequests();
        Http::fake([$endpoint.'*' => Http::response(['data' => []])]);
        $this->post(route('ai-oauth.test', 'claude'))->assertRedirect();
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $endpoint)
            && $request->hasHeader('Authorization', 'Bearer operator-fixture') && ! $request->hasHeader('x-api-key'));
    }

    public function test_regular_users_cannot_read_or_change_installation_oauth_settings(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->actingAs(User::factory()->create());

        $this->get(AiOAuthSettingsPage::getUrl(panel: 'admin'))->assertForbidden();
        $this->post(route('ai-oauth.save', 'gemini'), ['enabled' => '0'])->assertForbidden();
        $this->post(route('ai-oauth.test', 'gemini'))->assertForbidden();
        Http::assertNothingSent();
    }
}
