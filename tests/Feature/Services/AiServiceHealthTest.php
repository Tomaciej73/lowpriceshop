<?php

namespace Tests\Feature\Services;

use App\Dto\AiProviderConfigDto;
use App\Enums\AiProvider;
use App\Exceptions\AiProviderException;
use App\Services\Ai\AiProviderHealth;
use App\Services\AiService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * AiService is where a provider call is known to have succeeded or failed, so it is where
 * the circuit breaker is fed. Everything downstream only reads the resulting state.
 */
class AiServiceHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config()->set('cenowiec.ai_provider_breaker.failure_threshold', 1);
        config()->set('cenowiec.ai_provider_breaker.cooldown_seconds', 300);
    }

    public function test_a_failed_agent_run_feeds_the_circuit_breaker(): void
    {
        Http::fake(['*' => Http::response('upstream is unwell', 500)]);

        $provider = $this->provider();
        $health = AiProviderHealth::new();

        $this->assertFalse($health->isUnavailable($provider));

        try {
            AiService::new()->runAgent(
                'Do the thing.',
                fn (JsonSchema $schema): array => ['ok' => $schema->string()],
                'Go.',
                [],
                $provider,
            );
            $this->fail('The agent run should have failed against a 500.');
        } catch (AiProviderException) {
            // Expected: the run failed, which is what the breaker counts.
        }

        $this->assertTrue($health->isUnavailable($provider), 'A failed run did not open the breaker.');
    }

    public function test_a_reachability_check_does_not_open_the_circuit_breaker(): void
    {
        Http::fake(['*' => Http::response('upstream is unwell', 500)]);

        $provider = $this->provider();
        $health = AiProviderHealth::new();

        // A failure while listing models must leave the generation circuit breaker unchanged.
        $result = AiService::new()->testProviderConfig($provider);

        $this->assertSame('The provider is currently unreachable. Try again in a moment.', $result);

        $this->assertFalse(
            $health->isUnavailable($provider),
            'A reachability check must not open the breaker; only a real generation counts.'
        );
    }

    public function test_a_failed_ollama_generation_fails_the_test_even_if_models_are_listed(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/api/tags' => Http::response(['models' => [['name' => 'm']]]),
            '*' => Http::response('Model is still starting', 503),
        ]);
        $provider = $this->provider();

        $this->assertSame('The provider is currently unreachable. Try again in a moment.', AiService::new()->testProviderConfig($provider));
        $this->assertTrue(AiProviderHealth::new()->isUnavailable($provider));
    }

    private function provider(): AiProviderConfigDto
    {
        return new AiProviderConfigDto(
            id: 'p1',
            name: 'Local',
            type: AiProvider::Ollama,
            model: 'm',
            baseUrl: 'http://ai.example:11434',
            timeoutSeconds: 5,
        );
    }
}
