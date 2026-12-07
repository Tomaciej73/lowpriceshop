<?php

namespace Tests\Feature\Services;

use App\Dto\AiProviderConfigDto;
use App\Enums\AiProvider;
use App\Exceptions\AiProviderException;
use App\Services\Ai\ConfiguredStructuredAgent;
use App\Services\AiService;
use App\Services\Helpers\SettingsHelper;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;
use Tests\TestCase;

class AiServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SettingsHelper::$settings = null;
        Once::flush();
    }

    /**
     * Write AI settings into the Spatie settings store and clear caches so
     * IntegrationHelper re-reads them.
     *
     * @param  array<string, mixed>  $ai
     */
    private function setAiSettings(array $ai): void
    {
        SettingsHelper::setSetting('integrated_services', ['ai' => $ai]);
        SettingsHelper::$settings = null;
        Cache::flush();
        Once::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function setActiveProvider(array $overrides = []): void
    {
        $provider = array_merge([
            'id' => 'p1', 'name' => 'Test', 'type' => 'anthropic',
            'model' => 'claude-haiku-4-5-20251001',
            'api_key' => Crypt::encryptString('test-key'),
            'timeout_seconds' => 30, 'max_tokens' => 2000, 'temperature' => 0.1,
        ], $overrides);

        $this->setAiSettings([
            'enabled' => true,
            'default_provider_id' => $provider['id'],
            'providers' => [$provider],
        ]);
    }

    public function test_structured_returns_null_when_ai_is_disabled(): void
    {
        $this->setAiSettings(['enabled' => false, 'providers' => []]);

        $result = AiService::new()->structured(
            'Extract.',
            fn (JsonSchema $schema) => ['price' => $schema->number()->required()],
            '<html>...</html>',
        );

        $this->assertNull($result);
    }

    public function test_structured_returns_array_when_enabled_and_agent_is_faked(): void
    {
        $this->setActiveProvider();

        ConfiguredStructuredAgent::fake([
            ['price' => 19.99, 'currency' => 'USD'],
        ]);

        $result = AiService::new()->structured(
            'Extract.',
            fn (JsonSchema $schema) => [
                'price' => $schema->number()->required(),
                'currency' => $schema->string()->required(),
            ],
            '<html>...</html>',
        );

        $this->assertSame(['price' => 19.99, 'currency' => 'USD'], $result);
    }

    public function test_structured_throws_and_logs_redacted_when_sdk_throws(): void
    {
        // Provider api_key decrypts to 'test-key' (see setActiveProvider()).
        $this->setActiveProvider();
        $log = Log::spy();

        ConfiguredStructuredAgent::fake(function () {
            throw new \RuntimeException('Unauthorized: Bearer test-key was rejected');
        });

        try {
            AiService::new()->structured(
                'Extract.',
                fn (JsonSchema $schema) => ['price' => $schema->number()->required()],
                '<html>...</html>',
            );
            $this->fail('Expected AiProviderException to be thrown.');
        } catch (AiProviderException $e) {
            $this->assertSame('The AI operation could not be completed. Try again in a moment.', $e->getMessage());
        }

        $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $context['provider'] === 'anthropic' && $context['stage'] === 'inference'
                && str_contains($message, 'RuntimeException') && ! str_contains($message, 'test-key')
                && ! str_contains(json_encode($context), 'test-key');
        })->once();
    }

    public function test_structured_returns_null_when_default_points_nowhere(): void
    {
        $this->setAiSettings(['enabled' => true, 'default_provider_id' => 'gone', 'providers' => [
            ['id' => 'p1', 'name' => 'A', 'type' => 'anthropic'],
        ]]);

        $result = AiService::new()->structured('x',
            fn (JsonSchema $s) => ['ok' => $s->integer()->required()], 'p');

        $this->assertNull($result);
    }

    public function test_test_connection_returns_string_when_ai_is_disabled(): void
    {
        $this->setAiSettings(['enabled' => false, 'providers' => []]);

        $result = AiService::new()->testConnection();

        $this->assertIsString($result);
        $this->assertSame('AI is not enabled.', $result);
    }

    public function test_test_connection_returns_true_when_enabled_and_agent_is_faked(): void
    {
        $this->setActiveProvider();

        ConfiguredStructuredAgent::fake([['ok' => 1]]);

        $result = AiService::new()->testConnection();

        $this->assertTrue($result);
    }

    public function test_test_connection_returns_error_string_when_sdk_throws(): void
    {
        $this->setActiveProvider();

        ConfiguredStructuredAgent::fake(function () {
            throw new \RuntimeException('boom');
        });

        $result = AiService::new()->testConnection();

        $this->assertIsString($result);
        $this->assertSame('The AI operation could not be completed. Try again in a moment.', $result);
    }

    public function test_admin_model_tests_use_the_selected_rows_credentials_and_endpoint(): void
    {
        $defaultUrl = config('ai.providers.openai.url');
        $first = new AiProviderConfigDto('first', 'First', AiProvider::OpenAI, 'fixture-model', 'https://proxy.example.test/v1', Crypt::encryptString('fixture-first-key'));
        $second = new AiProviderConfigDto('second', 'Second', AiProvider::OpenAI, 'fixture-model', apiKey: Crypt::encryptString('fixture-second-key'));
        Http::preventStrayRequests();
        Http::fake(['*/responses' => Http::response([
            'id' => 'resp_fixture', 'status' => 'completed',
            'output' => [['type' => 'message', 'role' => 'assistant', 'content' => [
                ['type' => 'output_text', 'text' => '{"ok":1}'],
            ]]],
        ])]);

        $service = AiService::new();
        $this->assertTrue($service->testProviderConfig($first));
        $this->assertTrue($service->testProviderConfig($second));
        Http::assertSent(fn (Request $request): bool => $request->url() === $first->baseUrl.'/responses'
            && $request->hasHeader('Authorization', 'Bearer fixture-first-key'));
        Http::assertSent(fn (Request $request): bool => $request->url() === rtrim($defaultUrl, '/').'/responses'
            && $request->hasHeader('Authorization', 'Bearer fixture-second-key'));
        $this->assertSame($defaultUrl, config('ai.providers.openai.url'));
    }

    public function test_test_connection_returns_true_when_ollama_is_reachable_and_model_present(): void
    {
        $this->setActiveProvider(['type' => 'ollama', 'api_key' => null,
            'base_url' => 'http://ai.example:11434', 'model' => 'gemma4:e4b']);

        Http::fake([
            '*/api/tags' => Http::response(['models' => [
                ['name' => 'gemma4:e4b'],
                ['name' => 'qwen2.5-coder:7b'],
            ]]),
        ]);
        ConfiguredStructuredAgent::fake([['ok' => 1]]);

        $result = AiService::new()->testConnection();

        $this->assertTrue($result);
    }

    public function test_test_connection_reports_when_ollama_model_is_missing(): void
    {
        $this->setActiveProvider(['type' => 'ollama', 'api_key' => null,
            'base_url' => 'http://ai.example:11434', 'model' => 'gemma4:e4b']);

        Http::fake(['*/api/tags' => Http::response(['models' => [['name' => 'qwen2.5-coder:7b']]])]);

        $result = AiService::new()->testConnection();

        $this->assertIsString($result);
        $this->assertSame('The selected model is unavailable. Choose a model you have access to.', $result);
    }

    public function test_test_connection_reports_when_ollama_is_unreachable(): void
    {
        $this->setActiveProvider(['type' => 'ollama', 'api_key' => null,
            'base_url' => 'http://unreachable:11434', 'model' => 'gemma4:e4b']);

        Http::fake(fn () => throw new ConnectionException('refused'));

        $result = AiService::new()->testConnection();

        $this->assertSame('The provider is currently unreachable. Try again in a moment.', $result);
    }
}
