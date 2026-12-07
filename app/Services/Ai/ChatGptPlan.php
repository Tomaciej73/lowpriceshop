<?php

namespace App\Services\Ai;

use App\Exceptions\AiConnectionFailure;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Support\ApplicationOrigin;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ChatGptPlan
{
    public const string CLIENT_ID_PATTERN = '/\Aoaiapp_[A-Za-z0-9_-]+\z/';

    private const string SCOPES = 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct';

    private const string LOCAL = 'local';

    private const string HOSTED = 'hosted';

    public function __construct(private AiOAuthConfiguration $configuration) {}

    public function allowsLocal(?User $user): bool
    {
        return (bool) config('cenowiec.ai_enabled') && $user?->isAdmin() && $user->hasVerifiedEmail()
            && (bool) $this->configuration->get('local')['enabled'] && $this->authorizationOrigin() !== null;
    }

    public function authorizationOrigin(): ?string
    {
        $privateOrigin = self::loopbackOrigin(config('app.url'));

        return $privateOrigin === null ? null : self::loopbackOrigin($this->configuration->get('local')['loopback_url'] ?: $privateOrigin);
    }

    public static function loopbackOrigin(?string $url): ?string
    {
        return config('chatgpt_plan.bind_host') === '127.0.0.1' ? ApplicationOrigin::loopback($url) : null;
    }

    public function hostedOrigin(): ?string
    {
        $hosted = $this->configuration->get('chatgpt');

        return config('cenowiec.ai_enabled') && $hosted['enabled'] && $this->validClientId($hosted['client_id'])
            && ($hosted['client_authentication'] === 'none' || filled($hosted['client_secret']))
            ? PersonalAiOAuth::webOrigin(allowLoopback: false) : null;
    }

    public function modeAt(User $user, string $origin): ?string
    {
        if ($user->hasVerifiedEmail() && $this->hostedOrigin() === $origin) {
            return self::HOSTED;
        }

        return $this->allowsLocal($user) && $this->authorizationOrigin() === $origin ? self::LOCAL : null;
    }

    private function storedConnection(User $user): ?UserAiConnection
    {
        return $user->aiConnections()->where('kind', UserAiConnection::CHATGPT_PLAN)->first();
    }

    public function connection(?User $user): ?UserAiConnection
    {
        if ($user === null || ! $user->hasVerifiedEmail()) {
            return null;
        }

        $connection = $this->storedConnection($user);
        $saved = $connection->credentials ?? [];
        $allowed = ($saved['mode'] ?? self::LOCAL) === self::HOSTED
            ? $this->hostedOrigin() !== null && ($saved['client_id'] ?? null) === $this->configuration->get('chatgpt')['client_id']
            : $this->allowsLocal($user);

        return $allowed && empty($saved['transferred_to']) ? $connection : null;
    }

    public function begin(User $user, string $redirectUri, string $mode): array
    {
        $connection = $this->storedConnection($user);
        $saved = $connection->credentials ?? [];
        $sameMode = ($saved['mode'] ?? self::LOCAL) === $mode;
        $clientId = $mode === self::HOSTED
            ? $this->configuration->get('chatgpt')['client_id']
            : ($sameMode ? ($saved['client_id'] ?? null) : null);
        $transaction = [
            'owner_id' => $user->getKey(),
            'auth_version' => (int) $user->auth_version,
            'revision' => $connection->revision ?? null,
            'state' => Str::random(64),
            'nonce' => Str::random(64),
            'verifier' => Str::random(64),
            'redirect_uri' => $redirectUri,
            'client_id' => $clientId,
            'mode' => $mode,
            'subject' => $sameMode && $clientId === ($saved['client_id'] ?? null) ? ($saved['subject'] ?? null) : null,
            'expires_at' => now()->timestamp + (int) config('chatgpt_plan.authorization_timeout_seconds'),
        ];
        $parameters = [
            'client_id' => $transaction['client_id'] ?? 'dynamic_agent_client',
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => self::SCOPES,
            'resource' => config('chatgpt_plan.resource'),
            'state' => $transaction['state'],
            'nonce' => $transaction['nonce'],
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '='),
        ];
        if ($mode === self::LOCAL) {
            $parameters['ext_agent_host_id'] = $this->hostId();
            if ($clientId === null) {
                $parameters['agent_name_hint'] = config('app.name');
            }
        }

        return [config('chatgpt_plan.authorize_url').'?'.http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986), $transaction];
    }

    public function complete(User $user, array $transaction, array $callback, string $mode): void
    {
        $clientId = $callback['client_id'] ?? $transaction['client_id'] ?? null;
        if (($transaction['owner_id'] ?? null) !== $user->getKey()
            || ($transaction['auth_version'] ?? null) !== (int) $user->auth_version
            || ($transaction['mode'] ?? null) !== $mode
            || ($mode === self::HOSTED && $clientId !== $this->configuration->get('chatgpt')['client_id'])
            || (isset($callback['iss']) && $callback['iss'] !== config('chatgpt_plan.issuer'))
            || ($transaction['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($callback['state'] ?? null) || ! hash_equals($transaction['state'], $callback['state'])) {
            throw new AiConnectionFailure('oauth_callback', 'session');
        }
        if (isset($callback['error'])) {
            $error = AiConnectionFailure::knownError($callback['error']);
            throw new AiConnectionFailure('oauth_callback', $error === 'access_denied' ? 'cancelled' : 'rejected', providerError: $error);
        }
        if (! is_string($callback['code'] ?? null) || blank($callback['code'])
            || ! $this->validClientId($clientId)
            || ($transaction['client_id'] !== null && $transaction['client_id'] !== $clientId)) {
            throw new AiConnectionFailure('oauth_callback', 'session');
        }

        $body = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $callback['code'],
            'code_verifier' => $transaction['verifier'],
            'redirect_uri' => $transaction['redirect_uri'],
        ], $mode, 'token_exchange');
        $tokens = $this->tokens($body, stage: 'token_exchange');
        $idToken = (string) ($body['id_token'] ?? '');
        $identity = $this->verifyIdToken($idToken, $clientId, $transaction['nonce']);
        if ($transaction['subject'] !== null && $transaction['subject'] !== $identity->sub) {
            throw new AiConnectionFailure('identity', 'access');
        }

        $details = $this->connectionDetails($tokens, $idToken, $clientId, $identity) + ['mode' => $mode];
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $transaction, $details): void {
            $current = $this->storedConnection($user);
            if (($current->revision ?? null) !== $transaction['revision']) {
                throw new AiConnectionFailure('oauth_callback', 'session');
            }

            $this->save($user, $details, $current->credentials['model'] ?? null);
        });
    }

    public function selectModel(User $user, string $model): void
    {
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $model): void {
            $connection = $this->connection($user);
            if ($connection === null || ! isset($connection->credentials['models'][$model])) {
                throw new AiConnectionFailure('model_save', 'model_unavailable');
            }

            $connection->update([
                'revision' => (string) Str::uuid(),
                'credentials' => array_replace($connection->credentials, [
                    'model' => $model,
                    'limit_reached' => false,
                ]),
            ]);
        });
    }

    public function pauseAtLimit(User $user, string $revision): void
    {
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $revision): void {
            $connection = $this->connection($user);
            if ($connection?->revision === $revision) {
                $connection->update(['credentials' => array_replace($connection->credentials, ['limit_reached' => true])]);
            }
        });
    }

    public function disconnect(User $user): bool
    {
        $saved = $this->lock((string) $user->getKey())->block(5, function () use ($user): ?array {
            $connection = $this->storedConnection($user);
            $credentials = $connection?->credentials;
            $connection?->delete();

            return $credentials;
        });
        if ($saved === null || ! empty($saved['transferred_to'])) {
            return true;
        }

        try {
            $response = $this->postClientForm($saved['mode'] ?? self::LOCAL, config('chatgpt_plan.revoke_url'), [
                'client_id' => $saved['client_id'],
                'token' => $saved['refresh_token'],
                'token_type_hint' => 'refresh_token',
            ]);
            AiConnectionFailure::requireSuccess($response, 'revoke');

            return true;
        } catch (Throwable $failure) {
            AiConnectionFailure::from($failure, 'revoke')->writeLog('chatgpt', 'plan', actorId: $user->getKey());

            return false;
        }
    }

    public function access(User $user, string $revision): ?array
    {
        return $this->lock((string) $user->getKey())->block(5, function () use ($user, $revision): ?array {
            $connection = $this->connection($user);
            if ($connection?->revision !== $revision) {
                return null;
            }

            $saved = $connection->credentials;
            if (! empty($saved['limit_reached'])) {
                throw new AiConnectionFailure('inference', 'limit');
            }
            if ($saved['expires_at'] <= now()->timestamp) {
                $tokens = $this->tokens($this->tokenRequest([
                    'grant_type' => 'refresh_token',
                    'client_id' => $saved['client_id'],
                    'refresh_token' => $saved['refresh_token'],
                ], $saved['mode'] ?? self::LOCAL, 'token_refresh'), $saved['scope'], 'token_refresh');
                $saved = $tokens + $saved;
                $connection->update(['credentials' => $saved]);
            }

            return Arr::only($saved, ['access_token', 'model']);
        });
    }

    public function export(User $user, string $recipient): string
    {
        abort_unless($this->allowsLocal($user), 403);

        return $this->lock((string) $user->getKey())->block(5, function () use ($user, $recipient): string {
            $connection = $this->storedConnection($user);
            if ($connection === null || ($connection->credentials['mode'] ?? self::LOCAL) !== self::LOCAL
                || $connection->credentials['expires_at'] <= now()->timestamp) {
                throw new RuntimeException('A recently authorized ChatGPT plan is required.');
            }

            $saved = $connection->credentials;
            $recipientFingerprint = hash('sha256', $recipient);
            if (isset($saved['transferred_to']) && $saved['transferred_to'] !== $recipientFingerprint) {
                throw new RuntimeException('Authorize a new ChatGPT session before exporting to another recipient.');
            }
            $bundle = Arr::only($saved, ['client_id', 'access_token', 'refresh_token', 'expires_at', 'scope', 'id_token', 'model']);
            $package = base64_encode(sodium_crypto_box_seal(json_encode($bundle, JSON_THROW_ON_ERROR), $recipient));

            $connection->update([
                'revision' => (string) Str::uuid(),
                'credentials' => array_replace($saved, ['use_in_search' => false, 'transferred_to' => $recipientFingerprint]),
            ]);
            $user->newQuery()->whereKey($user->getKey())->where('personal_ai_method', UserAiConnection::CHATGPT_PLAN)
                ->update(['personal_ai_method' => UserAiConnection::OFF]);

            return $package;
        });
    }

    public function import(User $user, array $bundle): void
    {
        abort_unless($this->allowsLocal($user), 403);
        $clientId = $bundle['client_id'] ?? null;
        $remaining = (int) ($bundle['expires_at'] ?? 0) - now()->timestamp;
        if (! $this->validClientId($clientId) || $remaining <= 0 || ! is_string($bundle['id_token'] ?? null)) {
            throw new RuntimeException('Invalid ChatGPT plan transfer.');
        }

        $tokens = $this->tokens(array_replace($bundle, ['expires_in' => $remaining, 'token_type' => 'Bearer']));
        $this->hostId();
        $identity = $this->verifyIdToken($bundle['id_token'], $clientId);
        $details = $this->connectionDetails($tokens, $bundle['id_token'], $clientId, $identity);

        $this->lock((string) $user->getKey())->block(5, fn () => $this->save($user, $details, $bundle['model'] ?? null));
    }

    public function request(): PendingRequest
    {
        return Http::connectTimeout((int) config('personal_ai.connect_timeout_seconds'))
            ->timeout((int) config('personal_ai.timeout_seconds'))->withoutRedirecting()->acceptJson();
    }

    private function postClientForm(string $mode, string $url, array $parameters): Response
    {
        $request = $this->request()->asForm();
        if ($mode === self::HOSTED) {
            $hosted = $this->configuration->get('chatgpt');
            if ($hosted['client_authentication'] === 'client_secret_basic' && filled($hosted['client_secret'])) {
                $request->withBasicAuth(urlencode($hosted['client_id']), urlencode($hosted['client_secret']));
            } elseif ($hosted['client_authentication'] === 'client_secret_post' && filled($hosted['client_secret'])) {
                $parameters['client_secret'] = $hosted['client_secret'];
            }
        }

        return $request->post($url, $parameters);
    }

    private function tokenRequest(array $parameters, string $mode, string $stage): array
    {
        $response = AiConnectionFailure::send($stage, fn () => $this->postClientForm($mode, config('chatgpt_plan.token_url'), $parameters + [
            'resource' => config('chatgpt_plan.resource'),
        ]));

        AiConnectionFailure::requireSuccess($response, $stage);
        if (! is_array($body = $response->json())) {
            throw new AiConnectionFailure($stage, 'invalid_response');
        }

        return $body;
    }

    private function tokens(array $body, ?string $previousScope = null, string $stage = 'token_exchange'): array
    {
        $scope = trim((string) ($body['scope'] ?? $previousScope));
        $lifetime = (int) ($body['expires_in'] ?? 0);
        if (array_diff(['chatgpt.tokens.use.direct', 'resource.invoke'], preg_split('/\s+/', $scope) ?: [])
            || ! is_string($body['access_token'] ?? null) || blank($body['access_token'])
            || ! is_string($body['refresh_token'] ?? null) || blank($body['refresh_token'])
            || $lifetime <= 0 || strcasecmp((string) ($body['token_type'] ?? ''), 'Bearer') !== 0) {
            throw new AiConnectionFailure($stage, 'consent');
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => $body['refresh_token'],
            'expires_at' => now()->timestamp + $lifetime,
            'scope' => $scope,
        ];
    }

    private function verifyIdToken(string $idToken, string $clientId, ?string $nonce = null): object
    {
        $response = AiConnectionFailure::send('identity', fn () => $this->request()->get(config('chatgpt_plan.jwks_url')));
        AiConnectionFailure::requireSuccess($response, 'identity');

        $keys = array_filter((array) $response->json('keys'), fn ($key): bool => is_array($key)
            && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig' && in_array('verify', (array) ($key['key_ops'] ?? ['verify']), true));
        $claims = JWT::decode($idToken, JWK::parseKeySet(['keys' => $keys], 'RS256'));
        $audience = (array) ($claims->aud ?? []);
        if (($claims->iss ?? null) !== config('chatgpt_plan.issuer') || ! in_array($clientId, $audience, true)
            || ((count($audience) > 1 || isset($claims->azp)) && ($claims->azp ?? null) !== $clientId)
            || empty($claims->exp) || ! is_string($claims->sub ?? null) || $claims->sub === ''
            || ($nonce !== null && (! is_string($claims->nonce ?? null) || ! hash_equals($nonce, $claims->nonce)))) {
            throw new AiConnectionFailure('identity', 'access');
        }

        return $claims;
    }

    private function connectionDetails(array $tokens, string $idToken, string $clientId, object $identity): array
    {
        $response = AiConnectionFailure::send('model_list', fn () => $this->request()->withToken($tokens['access_token'])->get(config('chatgpt_plan.resource').'/models'));
        AiConnectionFailure::requireSuccess($response, 'model_list');
        $models = collect($response->json('models', []))
            ->filter(fn ($row): bool => is_array($row) && ($row['visibility'] ?? null) === 'list'
                && is_string($row['slug'] ?? null) && filled($row['slug']) && is_string($row['display_name'] ?? null))
            ->pluck('display_name', 'slug')->all();
        if ($models === []) {
            throw new AiConnectionFailure('model_list', 'no_models');
        }

        return $tokens + [
            'id_token' => $idToken,
            'client_id' => $clientId,
            'subject' => $identity->sub,
            'email' => is_string($identity->email ?? null) ? $identity->email : null,
            'models' => $models,
        ];
    }

    private function save(User $user, array $details, mixed $model): void
    {
        $details['model'] = is_string($model) && isset($details['models'][$model]) ? $model : array_key_first($details['models']);
        $current = $this->storedConnection($user)?->credentials;
        $details['use_in_search'] = ($current['subject'] ?? null) === $details['subject'] && ($current['use_in_search'] ?? false);
        $user->aiConnections()->updateOrCreate(['kind' => UserAiConnection::CHATGPT_PLAN], [
            'revision' => (string) Str::uuid(),
            'credentials' => $details,
        ]);
    }

    private function validClientId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::CLIENT_ID_PATTERN, $value) === 1;
    }

    private function hostId(): string
    {
        return $this->lock('host')->block(5, function (): string {
            $path = config('chatgpt_plan.host_id_file');
            if (! File::exists($path)) {
                File::ensureDirectoryExists(dirname($path), 0755, true);
                File::replace($path, 'urn:uuid:'.Str::uuid(), 0644);
            }

            return trim(File::get($path));
        });
    }

    private function lock(string $name): Lock
    {
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();

        return $store->lock('chatgpt-plan:'.$name, (int) config('personal_ai.timeout_seconds') + 10);
    }
}
