<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Models\UserAiConnection;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ChatGptPlan
{
    private const string SCOPES = 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct';

    public function allows(?User $user): bool
    {
        return (bool) config('chatgpt_plan.enabled') && $user?->isAdmin() && $user->hasVerifiedEmail();
    }

    public function authorizationOrigin(): ?string
    {
        $origin = rtrim((string) (config('chatgpt_plan.loopback_url') ?: config('app.url')), '/');
        $parts = parse_url($origin);

        return config('chatgpt_plan.bind_host') === '127.0.0.1'
            && ($parts['scheme'] ?? null) === 'http' && ($parts['host'] ?? null) === '127.0.0.1'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']) && ($parts['path'] ?? '') === ''
            ? $origin : null;
    }

    public function connection(?User $user): ?UserAiConnection
    {
        return $user !== null && $this->allows($user)
            ? $user->aiConnections()->where('kind', UserAiConnection::CHATGPT_PLAN)->first()
            : null;
    }

    public function begin(User $user, string $redirectUri): array
    {
        abort_unless($this->allows($user) && $this->authorizationOrigin() !== null, 403);
        $connection = $this->connection($user);
        $saved = $connection->credentials ?? [];
        $transaction = [
            'owner_id' => $user->getKey(),
            'auth_version' => (int) $user->auth_version,
            'revision' => $connection->revision ?? null,
            'state' => Str::random(64),
            'nonce' => Str::random(64),
            'verifier' => Str::random(64),
            'redirect_uri' => $redirectUri,
            'client_id' => $saved['client_id'] ?? null,
            'subject' => $saved['subject'] ?? null,
            'expires_at' => now()->timestamp + (int) config('chatgpt_plan.authorization_timeout_seconds'),
        ];
        $parameters = [
            'client_id' => $transaction['client_id'] ?? 'dynamic_agent_client',
            'ext_agent_host_id' => $this->hostId(),
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => self::SCOPES,
            'resource' => config('chatgpt_plan.resource'),
            'state' => $transaction['state'],
            'nonce' => $transaction['nonce'],
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '='),
        ];
        if ($transaction['client_id'] === null) {
            $parameters['agent_name_hint'] = config('app.name');
        }

        return [config('chatgpt_plan.authorize_url').'?'.http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986), $transaction];
    }

    public function complete(User $user, array $transaction, array $callback): void
    {
        abort_unless($this->allows($user), 403);
        $clientId = $callback['client_id'] ?? $transaction['client_id'] ?? null;
        if (($transaction['owner_id'] ?? null) !== $user->getKey()
            || ($transaction['auth_version'] ?? null) !== (int) $user->auth_version
            || ($transaction['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($callback['state'] ?? null) || ! hash_equals($transaction['state'], $callback['state'])
            || isset($callback['error']) || ! is_string($callback['code'] ?? null) || blank($callback['code'])
            || ! $this->validClientId($clientId)
            || ($transaction['client_id'] !== null && $transaction['client_id'] !== $clientId)) {
            throw new RuntimeException('Invalid ChatGPT plan authorization.');
        }

        $body = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $callback['code'],
            'code_verifier' => $transaction['verifier'],
            'redirect_uri' => $transaction['redirect_uri'],
        ]);
        $tokens = $this->tokens($body);
        $idToken = (string) ($body['id_token'] ?? '');
        $identity = $this->verifyIdToken($idToken, $clientId, $transaction['nonce']);
        if ($transaction['subject'] !== null && $transaction['subject'] !== $identity->sub) {
            throw new RuntimeException('The ChatGPT account changed.');
        }

        $details = $this->connectionDetails($tokens, $idToken, $clientId, $identity);
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $transaction, $details): void {
            $current = $this->connection($user);
            if (($current->revision ?? null) !== $transaction['revision']) {
                throw new RuntimeException('The ChatGPT connection changed during authorization.');
            }

            $this->save($user, $details, $current->credentials['model'] ?? null);
        });
    }

    public function selectModel(User $user, string $model, bool $useInSearch): void
    {
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $model, $useInSearch): void {
            $connection = $this->connection($user);
            abort_unless($connection !== null && isset($connection->credentials['models'][$model]), 422);

            $connection->update([
                'revision' => (string) Str::uuid(),
                'credentials' => array_replace($connection->credentials, [
                    'model' => $model,
                    'use_in_search' => $useInSearch,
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
        abort_unless($this->allows($user), 403);
        $saved = $this->lock((string) $user->getKey())->block(5, function () use ($user): ?array {
            $connection = $this->connection($user);
            $credentials = $connection?->credentials;
            $connection?->delete();

            return $credentials;
        });
        if ($saved === null) {
            return true;
        }

        try {
            return $this->request()->asForm()->post(config('chatgpt_plan.revoke_url'), [
                'client_id' => $saved['client_id'],
                'token' => $saved['refresh_token'],
                'token_type_hint' => 'refresh_token',
            ])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    public function access(User $user, string $revision): ?array
    {
        if (! $this->allows($user)) {
            return null;
        }

        return $this->lock((string) $user->getKey())->block(5, function () use ($user, $revision): ?array {
            $connection = $this->connection($user);
            if ($connection?->revision !== $revision) {
                return null;
            }

            $saved = $connection->credentials;
            if (! empty($saved['limit_reached'])) {
                return null;
            }
            if ($saved['expires_at'] <= now()->timestamp) {
                $tokens = $this->tokens($this->tokenRequest([
                    'grant_type' => 'refresh_token',
                    'client_id' => $saved['client_id'],
                    'refresh_token' => $saved['refresh_token'],
                ]), $saved['scope']);
                $saved = $tokens + $saved;
                $connection->update(['credentials' => $saved]);
            }

            return Arr::only($saved, ['access_token', 'model']);
        });
    }

    public function export(User $user): array
    {
        return $this->lock((string) $user->getKey())->block(5, function () use ($user): array {
            $connection = $this->connection($user);
            if ($connection === null || $connection->credentials['expires_at'] <= now()->timestamp) {
                throw new RuntimeException('A recently authorized ChatGPT plan is required.');
            }

            $saved = $connection->credentials;
            $connection->update([
                'revision' => (string) Str::uuid(),
                'credentials' => array_replace($saved, ['use_in_search' => false]),
            ]);

            return Arr::only($saved, ['client_id', 'access_token', 'refresh_token', 'expires_at', 'scope', 'id_token', 'model']);
        });
    }

    public function import(User $user, array $bundle): void
    {
        abort_unless($this->allows($user), 403);
        $clientId = $bundle['client_id'] ?? null;
        $remaining = (int) ($bundle['expires_at'] ?? 0) - now()->timestamp;
        if (! $this->validClientId($clientId) || $remaining <= 0 || ! is_string($bundle['id_token'] ?? null)) {
            throw new RuntimeException('Invalid ChatGPT plan transfer.');
        }

        $tokens = $this->tokens(array_replace($bundle, ['expires_in' => $remaining, 'token_type' => 'Bearer']));
        $identity = $this->verifyIdToken($bundle['id_token'], $clientId);
        $details = $this->connectionDetails($tokens, $bundle['id_token'], $clientId, $identity);
        $this->hostId();

        $this->lock((string) $user->getKey())->block(5, fn () => $this->save($user, $details, $bundle['model'] ?? null));
    }

    public function request(): PendingRequest
    {
        return Http::connectTimeout((int) config('personal_ai.connect_timeout_seconds'))
            ->timeout((int) config('personal_ai.timeout_seconds'))->withoutRedirecting()->acceptJson();
    }

    private function tokenRequest(array $parameters): array
    {
        $response = $this->request()->asForm()->post(config('chatgpt_plan.token_url'), $parameters + [
            'resource' => config('chatgpt_plan.resource'),
        ]);

        if (! $response->successful() || ! is_array($body = $response->json())) {
            throw new RuntimeException('ChatGPT plan token request failed.');
        }

        return $body;
    }

    private function tokens(array $body, ?string $previousScope = null): array
    {
        $scope = trim((string) ($body['scope'] ?? $previousScope));
        $lifetime = (int) ($body['expires_in'] ?? 0);
        if (array_diff(['chatgpt.tokens.use.direct', 'resource.invoke'], preg_split('/\s+/', $scope) ?: [])
            || ! is_string($body['access_token'] ?? null) || blank($body['access_token'])
            || ! is_string($body['refresh_token'] ?? null) || blank($body['refresh_token'])
            || $lifetime <= 0 || strcasecmp((string) ($body['token_type'] ?? ''), 'Bearer') !== 0) {
            throw new RuntimeException('ChatGPT plan use was not authorized.');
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
        $response = $this->request()->get(config('chatgpt_plan.jwks_url'));
        if (! $response->successful()) {
            throw new RuntimeException('Unable to fetch ChatGPT signing keys.');
        }

        $keys = array_filter((array) $response->json('keys'), fn ($key): bool => is_array($key)
            && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig' && in_array('verify', (array) ($key['key_ops'] ?? ['verify']), true));
        $claims = JWT::decode($idToken, JWK::parseKeySet(['keys' => $keys], 'RS256'));
        $audience = (array) ($claims->aud ?? []);
        if (($claims->iss ?? null) !== config('chatgpt_plan.issuer') || ! in_array($clientId, $audience, true)
            || ((count($audience) > 1 || isset($claims->azp)) && ($claims->azp ?? null) !== $clientId)
            || empty($claims->exp) || ! is_string($claims->sub ?? null) || $claims->sub === ''
            || ($nonce !== null && (! is_string($claims->nonce ?? null) || ! hash_equals($nonce, $claims->nonce)))) {
            throw new RuntimeException('Unable to verify the ChatGPT account.');
        }

        return $claims;
    }

    private function connectionDetails(array $tokens, string $idToken, string $clientId, object $identity): array
    {
        $response = $this->request()->withToken($tokens['access_token'])->get(config('chatgpt_plan.resource').'/models');
        $models = collect($response->successful() ? $response->json('models', []) : [])
            ->filter(fn ($row): bool => is_array($row) && ($row['visibility'] ?? null) === 'list'
                && is_string($row['slug'] ?? null) && filled($row['slug']) && is_string($row['display_name'] ?? null))
            ->pluck('display_name', 'slug')->all();
        if ($models === []) {
            throw new RuntimeException('No models are available for this ChatGPT plan.');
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
        $current = $this->connection($user)?->credentials;
        $details['use_in_search'] = ($current['subject'] ?? null) === $details['subject'] && ($current['use_in_search'] ?? false);
        $user->aiConnections()->updateOrCreate(['kind' => UserAiConnection::CHATGPT_PLAN], [
            'revision' => (string) Str::uuid(),
            'credentials' => $details,
        ]);
    }

    private function validClientId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^oaiapp_[A-Za-z0-9_-]+$/D', $value) === 1;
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
