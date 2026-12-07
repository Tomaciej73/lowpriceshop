<?php

namespace App\Services\Ai;

use App\Exceptions\AiConnectionFailure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AiModelCatalog
{
    public function forKey(string $provider, string $key): array
    {
        $client = match ($provider) {
            'openai' => $this->client()->withToken($key),
            'gemini' => $this->client()->withHeaders(['x-goog-api-key' => $key]),
            'anthropic' => $this->client()->withHeaders(['x-api-key' => $key]),
            default => throw new AiConnectionFailure('model_list', 'configuration'),
        };

        return $this->load($provider, $client);
    }

    public function forOAuth(string $provider, string $token, ?string $project = null): array
    {
        $client = $this->client()->withToken($token);
        if ($provider === 'gemini') {
            $client->withHeaders(['x-goog-user-project' => $project]);
        }

        return $this->load($provider === 'claude' ? 'anthropic' : $provider, $client);
    }

    private function load(string $provider, PendingRequest $client): array
    {
        if ($provider === 'anthropic') {
            $client->withHeaders(['anthropic-version' => config('personal_ai.oauth.claude.api_version')]);
        }
        $parameters = match ($provider) {
            'anthropic' => ['limit' => 1000],
            'gemini' => ['pageSize' => 1000],
            default => [],
        };
        $response = AiConnectionFailure::send('model_list', fn () => $client->get(config('personal_ai.providers.'.$provider.'.url').'/models', $parameters));
        AiConnectionFailure::requireSuccess($response, 'model_list');

        $models = [];
        foreach ((array) $response->json($provider === 'gemini' ? 'models' : 'data', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            $name = $row['display_name'] ?? $id;
            if ($provider === 'gemini') {
                if (! in_array('generateContent', (array) ($row['supportedGenerationMethods'] ?? []), true)) {
                    continue;
                }
                $id = Str::after((string) ($row['name'] ?? ''), 'models/');
                $name = $row['displayName'] ?? $id;
            }
            if (is_string($id) && preg_match('/\A[a-zA-Z0-9._-]{1,120}\z/', $id)) {
                $models[$id] = is_string($name) && filled($name) ? Str::limit($name, 128, end: '') : $id;
            }
        }

        if ($models === []) {
            throw new AiConnectionFailure('model_list', 'no_models');
        }
        natcasesort($models);

        return $models;
    }

    private function client(): PendingRequest
    {
        return Http::connectTimeout((int) config('personal_ai.connect_timeout_seconds'))
            ->timeout((int) config('personal_ai.timeout_seconds'))->withoutRedirecting()->acceptJson();
    }
}
