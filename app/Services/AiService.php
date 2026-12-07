<?php

namespace App\Services;

use App\Dto\AiProviderConfigDto;
use App\Enums\AiProvider;
use App\Exceptions\AiConnectionFailure;
use App\Exceptions\AiProviderException;
use App\Services\Ai\AiProviderHealth;
use App\Services\Ai\ConfiguredStructuredAgent;
use App\Services\Helpers\IntegrationHelper;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

class AiService
{
    public function __construct(protected AiProviderHealth $health) {}

    public static function new(): self
    {
        return resolve(static::class);
    }

    public function isEnabled(): bool
    {
        return IntegrationHelper::isAiEnabled();
    }

    /**
     * Run a structured prompt through the given provider, or the active default.
     *
     * @param  Closure(JsonSchema): array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    public function structured(string $instructions, Closure $schema, string $prompt, ?AiProviderConfigDto $provider = null): ?array
    {
        if (! config('cenowiec.ai_enabled')) {
            return null;
        }
        $provider ??= IntegrationHelper::getActiveAiProvider();

        if ($provider === null) {
            return null;
        }

        return $this->runStructuredFor($provider, $instructions, $schema, $prompt);
    }

    /**
     * Run a tool-using structured agent and return the validated structured
     * output, or null. Used for agentic flows (e.g. config self-healing).
     *
     * @param  Closure(JsonSchema): array<string, mixed>  $schema
     * @param  array<int, Tool>  $tools
     * @return array<string, mixed>|null
     */
    public function runAgent(string $instructions, Closure $schema, string $prompt, array $tools, ?AiProviderConfigDto $provider = null, int $maxSteps = 25, ?int $timeout = null): ?array
    {
        if (! config('cenowiec.ai_enabled')) {
            return null;
        }
        $provider ??= IntegrationHelper::getActiveAiProvider();

        if ($provider === null) {
            return null;
        }

        $agent = new ConfiguredStructuredAgent(
            instructions: $instructions,
            tools: $tools,
            schema: $schema,
            temperature: $provider->temperature,
            maxTokens: $provider->maxTokens,
            maxSteps: $maxSteps,
        );

        try {
            $response = $this->promptFor($agent, $prompt, $provider, $timeout);

            $this->health->recordSuccess($provider);

            return $response->toArray();
        } catch (Throwable $e) {
            $this->health->recordFailure($provider);
            $failure = AiConnectionFailure::from($e, 'agent');

            throw new AiProviderException($this->reportFailure($provider, $failure), previous: $failure);
        }
    }

    /**
     * @param  Closure(JsonSchema): array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    protected function runStructuredFor(AiProviderConfigDto $provider, string $instructions, Closure $schema, string $prompt, string $stage = 'inference'): ?array
    {
        $agent = new ConfiguredStructuredAgent(
            instructions: $instructions,
            schema: $schema,
            temperature: $provider->temperature,
            maxTokens: $provider->maxTokens,
        );

        try {
            $response = $this->promptFor($agent, $prompt, $provider);

            $this->health->recordSuccess($provider);

            return $response->toArray();
        } catch (Throwable $e) {
            $this->health->recordFailure($provider);
            $failure = AiConnectionFailure::from($e, $stage);

            throw new AiProviderException($this->reportFailure($provider, $failure), previous: $failure);
        }
    }

    /**
     * @return true|string true on success, an error message on failure
     */
    public function testConnection(): true|string
    {
        if (! $this->isEnabled()) {
            return __('AI is not enabled.');
        }

        $provider = IntegrationHelper::getActiveAiProvider();

        if ($provider === null) {
            return __('No AI provider is configured.');
        }

        return $this->testProviderConfig($provider);
    }

    /**
     * @return true|string true on success, an error message on failure
     */
    public function testProviderConfig(AiProviderConfigDto $provider): true|string
    {
        if (! config('cenowiec.ai_enabled')) {
            return __('AI is not enabled.');
        }
        if ($provider->type === AiProvider::Ollama && ($status = $this->testOllamaConnection($provider)) !== true) {
            return $status;
        }

        try {
            $result = $this->runStructuredFor(
                $provider,
                'Reply with the number 1.',
                fn (JsonSchema $schema) => ['ok' => $schema->integer()->required()],
                'Return 1.',
                'model_test',
            );
        } catch (AiProviderException $e) {
            return $e->getMessage();
        }

        return ($result['ok'] ?? null) === 1
            ? true : $this->reportFailure($provider, new AiConnectionFailure('model_test', 'invalid_response'));
    }

    /**
     * @return true|string true on success, an error message on failure
     */
    protected function testOllamaConnection(AiProviderConfigDto $provider): true|string
    {
        // Deliberately does not close the circuit breaker on success: listing models only
        // proves the HTTP front end is up. An Ollama host can serve /api/tags instantly
        // while /api/chat never returns, which is precisely the state the breaker exists
        // for. Only a completed generation counts as recovery.
        $baseUrl = $provider->baseUrl;

        if (blank($baseUrl)) {
            return $this->reportFailure($provider, new AiConnectionFailure('model_list', 'configuration'));
        }

        try {
            $models = OllamaService::new()->listModels($baseUrl);
        } catch (Throwable $e) {
            return $this->reportFailure($provider, AiConnectionFailure::from($e, 'model_list'));
        }

        if (blank($provider->model)) {
            return $this->reportFailure($provider, new AiConnectionFailure('model_test', 'model_unavailable'));
        }

        if (! in_array($provider->model, $models, true)) {
            return $this->reportFailure($provider, new AiConnectionFailure('model_list', 'model_unavailable'));
        }

        return true;
    }

    private function reportFailure(AiProviderConfigDto $provider, AiConnectionFailure $failure): string
    {
        $failure->writeLog($provider->type->driver(), 'server', $provider->model, auth()->id(), $this->decrypt($provider->apiKey));

        return $failure->feedback('server');
    }

    private function promptFor(ConfiguredStructuredAgent $agent, string $prompt, AiProviderConfigDto $provider, ?int $timeout = null): StructuredAgentResponse
    {
        $driver = $provider->type->driver();
        $credentials = array_replace(config('ai.providers.'.$driver), ['key' => $this->decrypt($provider->apiKey)]);
        if (filled($provider->baseUrl)) {
            $credentials['url'] = $provider->baseUrl;
        }

        // Keep per-provider settings out of the SDK's shared driver configuration.
        $instance = app(AiManager::class)->build($credentials);

        return $agent->prompt($prompt, provider: $instance->name(), model: $provider->model,
            timeout: $timeout ?? $provider->timeoutSeconds);
    }

    protected function decrypt(?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            Log::warning('Nie można odszyfrować klucza API dostawcy AI; sprawdź APP_KEY i zapisane dane dostępowe.');

            return null;
        }
    }
}
