<?php

namespace App\Services\Ai;

use App\Exceptions\AiConnectionFailure;
use App\Models\User;
use App\Models\UserAiConnection;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class PersonalAiOAuth
{
    public const array CONNECTIONS = [
        'gemini' => UserAiConnection::GEMINI_OAUTH,
        'claude' => UserAiConnection::CLAUDE_OAUTH,
    ];

    public function __construct(private AiOAuthConfiguration $configuration, private AiModelCatalog $models) {}

    public static function webOrigin(bool $allowLoopback = true): ?string
    {
        $origin = rtrim((string) config('app.url'), '/');
        $parts = parse_url($origin);
        $validScheme = ($parts['scheme'] ?? null) === 'https'
            || ($allowLoopback && ($parts['scheme'] ?? null) === 'http'
                && in_array($parts['host'] ?? null, ['localhost', '127.0.0.1'], true));

        return $validScheme && filled($parts['host'] ?? null) && ($parts['path'] ?? '') === ''
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            ? $origin : null;
    }

    public function configured(string $provider): bool
    {
        if (! config('cenowiec.ai_enabled') || ! isset(self::CONNECTIONS[$provider]) || self::webOrigin() === null) {
            return false;
        }

        $config = $this->configuration->get($provider);
        if (! $config['enabled'] || blank($config['client_id'])) {
            return false;
        }

        return $provider === 'gemini'
            ? filled($config['client_secret'])
            : $this->configuration->hasClaudeCredential($config, 'client_assertion')
                && $this->configuration->hasClaudeCredential($config, 'operator_token');
    }

    public function usable(UserAiConnection $connection): bool
    {
        $provider = array_search($connection->kind, self::CONNECTIONS, true);

        return $provider !== false && $this->configured($provider)
            && ($connection->credentials['client_id'] ?? null) === $this->configuration->get($provider)['client_id']
            && filled($connection->credentials['access_token'] ?? null);
    }

    public function begin(User $user, string $provider, string $redirect, array $settings): array
    {
        abort_unless($this->configured($provider), 403);
        $config = $this->configuration->get($provider);
        $connection = $provider === 'claude' ? $this->claudeProfile($user, $config) : $this->connection($user, $provider);
        $transaction = [
            'owner_id' => $user->getKey(),
            'auth_version' => (int) $user->auth_version,
            'revision' => $connection?->revision,
            'state' => Str::random(64),
            'verifier' => Str::random(64),
            'redirect_uri' => $redirect,
            'client_id' => $config['client_id'],
            'expires_at' => now()->addMinutes(10)->timestamp,
            'settings' => $settings,
        ];
        $parameters = [
            'client_id' => $config['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $redirect,
            'state' => $transaction['state'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($provider === 'gemini') {
            $parameters += [
                'scope' => 'openid email '.$config['api_scope'],
                'access_type' => 'offline',
                'prompt' => 'consent select_account',
            ];
        } else {
            $par = AiConnectionFailure::send('oauth_prepare', fn () => $this->request()->post($config['par_url'], $parameters + $this->clientAuthentication($provider, $config) + [
                'scope' => 'billing:attribution offline_access',
                'connection_type' => 'organization_shared',
                'connection_auth_target' => 'platform',
                'user_profile_id' => $connection->credentials['profile_id'],
            ]));
            AiConnectionFailure::requireSuccess($par, 'oauth_prepare');
            $requestUri = $par->json('request_uri');
            if ($par->status() !== 201 || ! is_string($requestUri) || blank($requestUri)) {
                throw new AiConnectionFailure('oauth_prepare', 'invalid_response', $par->status());
            }
            $parameters = ['client_id' => $config['client_id'], 'request_uri' => $requestUri];
        }

        return [$config['authorize_url'].'?'.http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986), $transaction];
    }

    public function complete(User $user, string $provider, array $transaction, array $callback): ?AiConnectionFailure
    {
        abort_unless($this->configured($provider), 403);
        $config = $this->configuration->get($provider);
        if (($transaction['owner_id'] ?? null) !== $user->getKey()
            || ($transaction['auth_version'] ?? null) !== (int) $user->auth_version
            || ($transaction['client_id'] ?? null) !== $config['client_id']
            || ($transaction['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($callback['state'] ?? null) || ! hash_equals($transaction['state'], $callback['state'])) {
            throw new AiConnectionFailure('oauth_callback', 'session');
        }
        if (isset($callback['error'])) {
            $error = AiConnectionFailure::knownError($callback['error']);
            throw new AiConnectionFailure('oauth_callback', $error === 'access_denied' ? 'cancelled' : 'rejected', providerError: $error);
        }
        if (! is_string($callback['code'] ?? null) || blank($callback['code'])
            || ($provider === 'claude' && ($callback['iss'] ?? null) !== $config['issuer'])) {
            throw new AiConnectionFailure('oauth_callback', 'session');
        }

        return $this->lock($user, $provider, 4)->block(5, function () use ($user, $provider, $config, $transaction, $callback): ?AiConnectionFailure {
            $connection = $this->connection($user, $provider);
            if ($connection?->revision !== $transaction['revision']) {
                throw new AiConnectionFailure('oauth_callback', 'session');
            }

            $response = AiConnectionFailure::send('token_exchange', fn () => $this->request()->asForm()->post($config['token_url'], $this->clientAuthentication($provider, $config) + [
                'grant_type' => 'authorization_code',
                'code' => $callback['code'],
                'redirect_uri' => $transaction['redirect_uri'],
                'code_verifier' => $transaction['verifier'],
            ]));
            AiConnectionFailure::requireSuccess($response, 'token_exchange');
            $tokens = $this->tokens((array) $response->json(), $config['api_scope'], 'token_exchange');
            $credentials = $tokens + $transaction['settings'] + ['client_id' => $config['client_id']];
            if ($provider === 'gemini') {
                $credentials += $this->geminiIdentity($config, $credentials);
            } else {
                $credentials['profile_id'] = $connection->credentials['profile_id'];
                $credentials['connection_id'] = $this->identifier($response->json('connection_id'), 'ocon_');
            }
            $catalogFailure = null;
            try {
                if (blank($credentials['model'] ?? null)) {
                    $credentials['models'] = $this->models->forOAuth($provider, $tokens['access_token'], $credentials['project_id'] ?? null);
                }
            } catch (AiConnectionFailure $failure) {
                // Preserve the authorized account if only the model listing failed.
                $catalogFailure = $failure;
            }

            $user->aiConnections()->updateOrCreate(['kind' => self::CONNECTIONS[$provider]], [
                'revision' => (string) Str::uuid(),
                'credentials' => $credentials,
            ]);

            return $catalogFailure;
        });
    }

    public function disconnect(User $user, string $provider): bool
    {
        $config = $this->configuration->get($provider);

        return $this->lock($user, $provider)->block(5, function () use ($user, $provider, $config): bool {
            $connection = $this->connection($user, $provider);
            $saved = $connection->credentials ?? [];
            $previous = $saved['refresh_token'] ?? null;
            if ($provider === 'claude' && isset($saved['profile_id'])) {
                $connection->update([
                    'revision' => (string) Str::uuid(),
                    'credentials' => ['profile_id' => $saved['profile_id'], 'client_id' => $saved['client_id']],
                ]);
            } else {
                $connection?->delete();
            }

            if ($previous === null) {
                return true;
            }
            try {
                $params = $provider === 'claude'
                    ? $this->clientAuthentication($provider, $config) + ['connection_id' => $saved['connection_id']]
                    : ['token' => $previous];

                AiConnectionFailure::requireSuccess($this->request()->asForm()->post($config['revoke_url'], $params), 'revoke');

                return true;
            } catch (Throwable $failure) {
                AiConnectionFailure::from($failure, 'revoke')->writeLog($provider, 'oauth', actorId: $user->getKey());

                return false;
            }
        });
    }

    public function selectModel(User $user, string $provider, string $model): void
    {
        $this->lock($user, $provider)->block(5, function () use ($user, $provider, $model): void {
            $connection = $this->connection($user, $provider);
            if ($connection === null || ! $this->usable($connection)) {
                throw new AiConnectionFailure('model_save', 'reconnect');
            }
            $connection->update([
                'revision' => (string) Str::uuid(),
                'credentials' => array_replace($connection->credentials, ['model' => $model]),
            ]);
        });
    }

    public function checkClaudeOperator(): bool
    {
        if (! $this->configured('claude')) {
            return false;
        }
        $config = $this->configuration->get('claude');

        $response = AiConnectionFailure::send('model_list', fn () => $this->request()->withToken($this->claudeToken($config, 'operator_token'))
            ->withHeaders(['anthropic-version' => $config['api_version']])
            ->get(config('personal_ai.providers.anthropic.url').'/models', ['limit' => 1]));
        AiConnectionFailure::requireSuccess($response, 'model_list');

        return true;
    }

    public function generate(User $user, UserAiConnection $connection, string $instructions, string $input): ?string
    {
        $provider = array_search($connection->kind, self::CONNECTIONS, true);
        if ($provider === false || ($saved = $this->access($user, $provider, $connection->revision)) === null) {
            throw new AiConnectionFailure('inference', 'reconnect');
        }

        $client = $this->request()->withToken($saved['access_token']);
        $maxTokens = (int) config('personal_ai.max_output_tokens');
        if ($provider === 'gemini') {
            $response = $client->withHeaders(['x-goog-user-project' => $saved['project_id']])
                ->post(config('personal_ai.providers.gemini.url').'/models/'.rawurlencode($saved['model']).':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $instructions]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $input]]]],
                    'generationConfig' => ['maxOutputTokens' => $maxTokens, 'responseMimeType' => 'application/json'],
                ]);
            $text = $response->json('candidates.0.content.parts.0.text');
        } else {
            $response = $client->withHeaders(['anthropic-version' => config('personal_ai.oauth.claude.api_version')])
                ->post(config('personal_ai.providers.anthropic.url').'/messages', [
                    'model' => $saved['model'],
                    'system' => $instructions,
                    'messages' => [['role' => 'user', 'content' => $input]],
                    'max_tokens' => $maxTokens,
                ]);
            $text = collect($response->json('content', []))->firstWhere('type', 'text')['text'] ?? null;
        }

        AiConnectionFailure::requireSuccess($response, 'inference');

        return is_string($text) ? data_get(json_decode($text, true), 'query') : null;
    }

    private function access(User $user, string $provider, string $revision): ?array
    {
        return $this->lock($user, $provider)->block(5, function () use ($user, $provider, $revision): ?array {
            $connection = $this->connection($user, $provider);
            if ($connection?->revision !== $revision || ! $this->usable($connection)) {
                return null;
            }

            $saved = $connection->credentials;
            if (! empty($saved['reconnect_required'])) {
                throw new AiConnectionFailure('token_refresh', 'reconnect');
            }
            if ($saved['expires_at'] > now()->timestamp) {
                return $saved;
            }

            $config = $this->configuration->get($provider);
            $parameters = $this->clientAuthentication($provider, $config) + [
                'grant_type' => 'refresh_token',
                'refresh_token' => $saved['refresh_token'],
            ];
            if ($provider === 'claude') {
                // A lost response may have consumed this rotating refresh token.
                $connection->update(['credentials' => array_replace($saved, ['reconnect_required' => true])]);
            }
            $response = AiConnectionFailure::send('token_refresh', fn () => $this->request()->asForm()->post($config['token_url'], $parameters));
            if (! $response->successful()) {
                if ($response->json('error') === 'invalid_grant') {
                    $connection->update(['credentials' => array_replace($saved, ['reconnect_required' => true])]);
                } elseif ($provider === 'claude' && ($response->clientError() || ($response->status() === 503
                    && filled($response->header('Retry-After')) && $response->json('type') === 'error'))) {
                    $connection->update(['credentials' => $saved]);
                }

                throw AiConnectionFailure::response($response, 'token_refresh');
            }

            $tokens = $this->tokens((array) $response->json(), $config['api_scope'], 'token_refresh', $provider === 'gemini' ? $saved : []);
            $saved = array_replace($saved, $tokens);
            $connection->update(['credentials' => $saved]);

            return $saved;
        });
    }

    private function geminiIdentity(array $config, array $credentials): array
    {
        $identity = AiConnectionFailure::send('identity', fn () => $this->request()->withToken($credentials['access_token'])->get($config['user_info_url']));
        AiConnectionFailure::requireSuccess($identity, 'identity');
        $email = $identity->json('email');
        if (! is_string($email) || $identity->json('email_verified') !== true) {
            throw new AiConnectionFailure('identity', 'access');
        }

        if (blank($credentials['model'] ?? null)) {
            return ['email' => $email];
        }
        $model = AiConnectionFailure::send('model_list', fn () => $this->request()->withToken($credentials['access_token'])
            ->withHeaders(['x-goog-user-project' => $credentials['project_id']])
            ->get(config('personal_ai.providers.gemini.url').'/models/'.rawurlencode($credentials['model'])));
        AiConnectionFailure::requireSuccess($model, 'model_list');
        if (! in_array('generateContent', (array) $model->json('supportedGenerationMethods'), true)) {
            throw new AiConnectionFailure('model_list', 'model_unavailable');
        }

        return ['email' => $email];
    }

    private function claudeProfile(User $user, array $config): UserAiConnection
    {
        return $this->lock($user, 'claude')->block(5, function () use ($user, $config): UserAiConnection {
            $current = $this->connection($user, 'claude');
            if (isset($current->credentials['profile_id']) && $current->credentials['client_id'] === $config['client_id']) {
                return $current;
            }

            $response = AiConnectionFailure::send('oauth_profile', fn () => $this->request()->withToken($this->claudeToken($config, 'operator_token'))
                ->withHeaders(['anthropic-version' => $config['api_version']])
                ->post(config('personal_ai.providers.anthropic.url').'/user_profiles', [
                    'external_user_details' => [
                        'reference_id' => hash_hmac('sha256', 'claude-profile:'.$user->getKey(), config('app.key')),
                    ],
                ]));
            AiConnectionFailure::requireSuccess($response, 'oauth_profile');
            $profile = $this->identifier($response->json('id'), 'uprof_');

            return $user->aiConnections()->updateOrCreate(['kind' => UserAiConnection::CLAUDE_OAUTH], [
                'revision' => (string) Str::uuid(),
                'credentials' => ['profile_id' => $profile, 'client_id' => $config['client_id']],
            ]);
        });
    }

    private function identifier(mixed $value, string $prefix): string
    {
        if (! is_string($value) || ! str_starts_with($value, $prefix) || preg_match('/\A[a-zA-Z0-9_-]+\z/', $value) !== 1) {
            throw new AiConnectionFailure('identity', 'invalid_response');
        }

        return $value;
    }

    private function clientAuthentication(string $provider, array $config): array
    {
        return ['client_id' => $config['client_id']] + ($provider === 'gemini'
            ? ['client_secret' => $config['client_secret']]
            : [
                'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                'client_assertion' => $this->claudeToken($config, 'client_assertion'),
            ]);
    }

    private function claudeToken(array $config, string $field): string
    {
        $path = $config[$field === 'client_assertion' ? 'assertion_file' : 'operator_token_file'] ?? null;
        $token = trim((string) ($config[$field] ?? ''));
        if ($config['credential_source'] === 'mounted') {
            $token = is_string($path) && is_readable($path) ? trim((string) file_get_contents($path, length: 16_384)) : '';
        }
        if (blank($token)) {
            throw new AiConnectionFailure('oauth_client', 'configuration');
        }

        return $token;
    }

    private function tokens(array $body, string $requiredScope, string $stage, array $previous = []): array
    {
        $scope = (string) ($body['scope'] ?? $previous['scope'] ?? '');
        $refresh = $body['refresh_token'] ?? $previous['refresh_token'] ?? null;
        $lifetime = (int) ($body['expires_in'] ?? 0);
        if (! in_array($requiredScope, preg_split('/\s+/', trim($scope)) ?: [], true)
            || ! is_string($body['access_token'] ?? null) || blank($body['access_token'])
            || ! is_string($refresh) || blank($refresh) || $lifetime <= 0
            || strcasecmp((string) ($body['token_type'] ?? ''), 'Bearer') !== 0) {
            throw new AiConnectionFailure($stage, 'consent');
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => $refresh,
            'expires_at' => now()->timestamp + $lifetime,
            'scope' => $scope,
        ];
    }

    private function connection(User $user, string $provider): ?UserAiConnection
    {
        return $user->aiConnections()->where('kind', self::CONNECTIONS[$provider])->first();
    }

    private function request(): PendingRequest
    {
        return Http::connectTimeout((int) config('personal_ai.connect_timeout_seconds'))
            ->timeout((int) config('personal_ai.timeout_seconds'))->withoutRedirecting()->acceptJson();
    }

    private function lock(User $user, string $provider, int $requests = 1): Lock
    {
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();

        return $store->lock('personal-ai-oauth:'.$provider.':'.$user->getKey(), (int) config('personal_ai.timeout_seconds') * $requests + 10);
    }
}
