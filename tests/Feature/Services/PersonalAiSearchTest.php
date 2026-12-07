<?php

namespace Tests\Feature\Services;

use App\Jobs\CacheSearchResults;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Services\Ai\PersonalAiSearch;
use App\Services\SearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PersonalAiSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_verified_user_can_save_and_remove_only_their_own_encrypted_api_key(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $foreign = $this->apiConnection($other, 'fixture-other-key');
        $this->actingAs($user);

        $this->get(route('filament.admin.pages.personal-ai'))->assertOk()
            ->assertSeeText('Your API provider')->assertDontSeeText('Continue with ChatGPT');
        $this->post(route('personal-ai.key.save'), [
            'provider' => 'openai', 'model' => 'test-model', 'api_key' => 'fixture-own-key', 'use_in_search' => '1',
            'user_id' => $other->getKey(),
        ])->assertRedirect(route('filament.admin.pages.personal-ai'));

        $connection = $user->aiConnections()->sole();
        $this->assertSame('fixture-own-key', $connection->credentials['api_key']);
        $this->assertStringNotContainsString('fixture-own-key', DB::table('user_ai_connections')->where('id', $connection->getKey())->value('credentials'));
        $this->assertArrayNotHasKey('credentials', $connection->toArray());
        $this->get(route('filament.admin.pages.personal-ai'))->assertOk()->assertDontSee('fixture-own-key');

        $this->delete(route('personal-ai.key.remove'))->assertRedirect();
        $this->assertFalse($user->aiConnections()->exists());
        $this->assertSame('fixture-other-key', $foreign->fresh()->credentials['api_key']);
    }

    public function test_invalid_key_form_data_is_never_flashed_to_the_session(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post(route('personal-ai.key.save'), [
            'provider' => 'custom', 'model' => 'test-model', 'api_key' => 'fixture-private-key',
            'url' => 'https://other.example.test',
        ])->assertSessionHasErrors('provider');

        $this->assertNull(session()->getOldInput('api_key'));
        $this->assertSame(0, UserAiConnection::count());
    }

    #[DataProvider('providerCatalogs')]
    public function test_a_user_can_choose_a_model_from_their_api_keys_catalog(string $provider, string $header, string $credential, array $response): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $models = config('personal_ai.providers.'.$provider.'.url').'/models';
        Http::preventStrayRequests();
        Http::fake([$models.'*' => Http::response($response)]);

        $this->post(route('personal-ai.key.save'), ['provider' => $provider, 'api_key' => 'fixture-own-key'])
            ->assertRedirect()->assertSessionHas('filament.notifications.0.title', 'Connection saved. Choose a model.');
        $this->assertNull($user->aiConnections()->sole()->credentials['model']);
        $this->assertNull(app(PersonalAiSearch::class)->active($user->fresh()));
        $this->get(route('filament.admin.pages.personal-ai'))->assertOk()->assertSee('value="test-model"', false)
            ->assertDontSee('fixture-own-key');

        $this->post(route('personal-ai.key.save'), ['provider' => $provider, 'model' => 'test-model'])
            ->assertSessionHasNoErrors();
        $this->assertSame('test-model', $user->aiConnections()->sole()->credentials['model']);
        $this->assertNull(app(PersonalAiSearch::class)->active($user->fresh()));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $models) && $request->hasHeader($header, $credential));
        Http::assertSentCount(1);
    }

    public static function providerCatalogs(): array
    {
        return [
            'OpenAI' => ['openai', 'Authorization', 'Bearer fixture-own-key', ['data' => [['id' => 'test-model']]]],
            'Gemini' => ['gemini', 'x-goog-api-key', 'fixture-own-key', ['models' => [
                ['name' => 'models/test-model', 'supportedGenerationMethods' => ['generateContent']],
            ]]],
            'Claude' => ['anthropic', 'x-api-key', 'fixture-own-key', ['data' => [['id' => 'test-model']]]],
        ];
    }

    public function test_a_rate_limit_during_a_model_test_reaches_the_toast_and_container_log_without_secrets(): void
    {
        $user = User::factory()->create();
        $this->apiConnection($user, 'fixture-own-key', 'anthropic');
        Http::preventStrayRequests();
        Http::fake([config('personal_ai.providers.anthropic.url').'/messages' => Http::response([
            'error' => ['type' => 'rate_limit_error', 'message' => 'Request with fixture-own-key failed'],
        ], 429, ['request-id' => 'req_fixture_rate_limit'])]);
        $log = Log::spy();

        $this->actingAs($user)->post(route('personal-ai.method.test'), ['method' => UserAiConnection::API_KEY])
            ->assertRedirect()->assertSessionHas('filament.notifications.0.title', 'Connection failed')
            ->assertSessionHas('filament.notifications.0.body', 'The provider limit was reached. Try again after it resets.');
        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($user): bool {
            return $context['provider'] === 'anthropic' && $context['stage'] === 'model_test' && $context['actor_id'] === $user->id
                && str_contains($message, 'HTTP 429') && str_contains($message, 'req_fixture_rate_limit')
                && ! str_contains($message, 'fixture-own-key') && ! str_contains(json_encode($context), 'fixture-own-key');
        })->once();
    }

    public function test_user_can_test_a_saved_model_before_enabling_it_for_search(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['personal_ai_method' => UserAiConnection::OFF])->save();
        $this->apiConnection($user, 'fixture-own-key');
        $other = User::factory()->create();
        $this->apiConnection($other, 'fixture-unrelated-key');
        $this->actingAs($user);
        $this->get(route('filament.admin.pages.personal-ai'))->assertOk()->assertSeeText('Test model');

        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_fixture', 'status' => 'completed',
                'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
                    ['type' => 'output_text', 'text' => '{"query":"Nawilżacz Smartmi Humidifier 3 Lite"}'],
                ]]],
            ]),
        ]);
        $this->post(route('personal-ai.method.test'), ['method' => UserAiConnection::API_KEY, 'user_id' => $other->id])
            ->assertRedirect(route('filament.admin.pages.personal-ai'))->assertSessionHasNoErrors();
        $this->assertSame(UserAiConnection::OFF, $user->fresh()->personal_ai_method);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer fixture-own-key')
            && $request['model'] === 'test-model');

        config(['cenowiec.ai_enabled' => false]);
        $this->post(route('personal-ai.method.test'), ['method' => UserAiConnection::API_KEY])->assertSessionHasErrors('method');
        Http::assertSentCount(1);
    }

    public function test_manual_search_uses_the_requesting_accounts_key_and_verifies_the_extra_results(): void
    {
        config([
            'services.searxng.enabled' => true,
            'services.searxng.url' => 'https://searx.example.test/search',
            'ai.providers.openai.key' => 'fixture-global-key',
        ]);
        $owner = User::factory()->create();
        $this->apiConnection($owner, 'fixture-own-key');
        $this->actingAs($owner);
        $query = 'Smartmi Humidifier 3 Lite';
        $proposal = 'Nawilżacz Smartmi Humidifier 3 Lite';
        $url = 'https://shop.example.test/p/smartmi';
        $job = new CacheSearchResults($query);
        $this->assertStringNotContainsString('fixture-own-key', serialize($job));

        Http::preventStrayRequests();
        Http::fake([
            'api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_fixture', 'status' => 'completed',
                'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
                    ['type' => 'output_text', 'text' => json_encode(['query' => $proposal], JSON_THROW_ON_ERROR)],
                ]]],
            ]),
            'searx.example.test/*' => fn (Request $request) => Http::response(['results' => $request['q'] === $proposal
                ? [['title' => $query, 'url' => $url]] : []]),
            'shop.example.test/*' => Http::response('<script type="application/ld+json">'.json_encode([
                '@type' => 'Product', 'name' => $query, 'offers' => [
                    '@type' => 'Offer', 'price' => 375, 'priceCurrency' => 'PLN', 'availability' => 'https://schema.org/InStock',
                ],
            ]).'</script>'),
        ]);
        $other = User::factory()->create();
        $this->apiConnection($other, 'fixture-other-key');
        $this->actingAs($other);
        $job->handle();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.openai.com/v1/responses'
            && $request->hasHeader('Authorization', 'Bearer fixture-own-key') && $request['model'] === 'test-model'
            && $request['store'] === false);
        $this->assertSame('fixture-global-key', config('ai.providers.openai.key'));
        $this->assertSame([$url], SearchService::new($query)->forUser($owner->id)->getCachedResultUrls());
        $this->assertSame([], SearchService::new($query)->forUser($other->id)->getCachedResultUrls());
    }

    #[DataProvider('providerResponses')]
    public function test_personal_connections_use_the_official_provider_api(string $provider, string $url, string $header, array $response): void
    {
        $user = User::factory()->create();
        $connection = $this->apiConnection($user, 'fixture-own-key', $provider);
        Http::preventStrayRequests();
        Http::fake([$url => Http::response($response)]);

        $result = app(PersonalAiSearch::class)->followUp($user->id, $connection->revision, 'run', 'Smartmi Humidifier 3 Lite');
        $this->assertSame(['query' => 'Nawilżacz Smartmi Humidifier 3 Lite'], $result);
        Http::assertSent(fn (Request $request): bool => $request->url() === $url
            && $request->hasHeader($header, 'fixture-own-key') && $request['model'] === 'test-model');
    }

    public static function providerResponses(): array
    {
        $text = '{"query":"Nawilżacz Smartmi Humidifier 3 Lite"}';

        return [
            'Claude' => ['anthropic', 'https://api.anthropic.com/v1/messages', 'x-api-key', [
                'model' => 'test-model', 'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn',
            ]],
            'Gemini' => ['gemini', 'https://generativelanguage.googleapis.com/v1beta/interactions', 'x-goog-api-key', [
                'status' => 'completed', 'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => $text]]]],
            ]],
        ];
    }

    public function test_a_queued_search_cannot_use_a_replaced_or_disabled_key(): void
    {
        Http::fake();
        $user = User::factory()->create();
        $connection = $this->apiConnection($user, 'fixture-old-key');
        $revision = $connection->revision;
        $connection->update([
            'revision' => 'changed',
            'credentials' => ['provider' => 'gemini', 'model' => 'new-model', 'api_key' => 'fixture-new-key', 'use_in_search' => false],
        ]);

        $this->assertSame([], app(PersonalAiSearch::class)->followUp($user->id, $revision, 'run', 'Smartmi 3 Lite'));
        Http::assertNothingSent();
    }

    private function apiConnection(User $user, string $key, string $provider = 'openai'): UserAiConnection
    {
        return $user->aiConnections()->create([
            'kind' => UserAiConnection::API_KEY, 'revision' => (string) Str::uuid(),
            'credentials' => ['provider' => $provider, 'model' => 'test-model', 'api_key' => $key, 'use_in_search' => true],
        ]);
    }
}
