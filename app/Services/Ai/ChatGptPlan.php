<?php

namespace App\Services\Ai;

use App\Enums\IntegratedServices;
use App\Models\User;
use App\Services\Accounts\AccountRules;
use App\Settings\AppSettings;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ChatGptPlan
{
    private const PLAN_SCOPE = 'chatgpt.tokens.use.direct';

    public function available(): bool
    {
        return config('chatgpt_plan.enabled')
            && config('chatgpt_plan.bind_host') === '127.0.0.1'
            && $this->authorizationOrigin() !== null
            && (app()->environment(['local', 'testing'])
                || (app()->isProduction() && $this->aiEnabled()));
    }

    public function authorizationOrigin(): ?string
    {
        $origin = rtrim((string) (config('chatgpt_plan.loopback_url') ?: config('app.url')), '/');
        $url = parse_url($origin);

        return ($url['scheme'] ?? null) === 'http' && ($url['host'] ?? null) === '127.0.0.1'
            && ! isset($url['user']) && ! isset($url['pass']) && ! isset($url['query']) && ! isset($url['fragment'])
            && ($url['path'] ?? '') === ''
            ? $origin : null;
    }

    public function allows(?User $user): bool
    {
        return $this->available() && $user?->isAdmin() && $user->hasVerifiedEmail();
    }

    public function request(): PendingRequest
    {
        return Http::connectTimeout((int) config('chatgpt_plan.connect_timeout_seconds'))
            ->timeout((int) config('chatgpt_plan.request_timeout_seconds'))
            ->withoutRedirecting()
            ->acceptJson();
    }

    public function begin(User $user, string $redirectUri): array
    {
        $this->requireAllowed($user);
        $saved = $this->read($user);
        $transaction = [
            'owner_id' => $user->getKey(),
            'state' => Str::random(64),
            'nonce' => Str::random(64),
            'verifier' => Str::random(64),
            'redirect_uri' => $redirectUri,
            'client_id' => $saved['client_id'] ?? null,
            'subject' => $saved['subject'] ?? null,
            'expires_at' => now()->timestamp + (int) config('chatgpt_plan.authorization_timeout_seconds'),
        ];
        $params = [
            'client_id' => $transaction['client_id'] ?? 'dynamic_agent_client',
            'ext_agent_host_id' => $this->hostId(),
            'response_type' => 'code',
            'redirect_uri' => $transaction['redirect_uri'],
            'scope' => 'openid profile email offline_access resource.invoke '.self::PLAN_SCOPE,
            'resource' => config('chatgpt_plan.resource'),
            'state' => $transaction['state'],
            'nonce' => $transaction['nonce'],
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $transaction['verifier'], true)), '+/', '-_'), '='),
        ];
        if ($transaction['client_id'] === null) {
            $params['agent_name_hint'] = config('app.name');
        } elseif (! empty($saved['id_token'])) {
            $params['id_token_hint'] = $saved['id_token'];
        }

        return [config('chatgpt_plan.authorize_url').'?'.http_build_query($params, encoding_type: PHP_QUERY_RFC3986), $transaction];
    }

    public function complete(User $user, array $transaction, array $callback): void
    {
        $this->requireAllowed($user);
        $clientId = $callback['client_id'] ?? $transaction['client_id'] ?? null;
        if (($transaction['owner_id'] ?? null) !== $user->getKey()
            || ($transaction['expires_at'] ?? 0) <= now()->timestamp
            || ! is_string($callback['state'] ?? null) || ! hash_equals($transaction['state'], $callback['state'])
            || isset($callback['error']) || ! is_string($callback['code'] ?? null) || blank($callback['code'])
            || ! is_string($clientId) || ! str_starts_with($clientId, 'oaiapp_')
            || ($transaction['client_id'] !== null && $transaction['client_id'] !== $clientId)) {
            throw new RuntimeException('Invalid ChatGPT plan authorization.');
        }

        $response = $this->request()->asForm()->post(config('chatgpt_plan.token_url'), [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $callback['code'],
            'code_verifier' => $transaction['verifier'],
            'redirect_uri' => $transaction['redirect_uri'],
            'resource' => config('chatgpt_plan.resource'),
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('ChatGPT plan code exchange failed.');
        }

        $tokens = $this->tokens((array) $response->json());
        $idToken = (string) $response->json('id_token');
        $identity = $this->verifyIdToken($idToken, $clientId, $transaction['nonce']);
        if ($transaction['subject'] !== null && $transaction['subject'] !== $identity->sub) {
            throw new RuntimeException('The ChatGPT account changed.');
        }

        $models = $this->models($tokens['access_token']);
        $this->lock((string) $user->getKey())->block(5, function () use ($user, $clientId, $idToken, $identity, $models, $tokens): void {
            $previous = $this->read($user);
            $model = $previous['model'] ?? '';

            $this->write($user, $tokens + [
                'connection_id' => (string) Str::uuid(),
                'client_id' => $clientId,
                'subject' => $identity->sub,
                'email' => is_string($identity->email ?? null) ? $identity->email : null,
                'id_token' => $idToken,
                'models' => $models,
                'model' => isset($models[$model]) ? $model : array_key_first($models),
            ]);
        });
    }

    public function status(?User $user): ?array
    {
        if (! $this->allows($user) || ($saved = $this->read($user)) === null) {
            return null;
        }

        return [
            'id' => $saved['connection_id'],
            'email' => $saved['email'] ?? null,
            'model' => $saved['model'],
            'models' => $saved['models'],
        ];
    }

    public function searchConnectionId(?User $user): ?string
    {
        $owner = $this->searchOwner($user);

        return $owner === null ? null : ($this->read($owner)['connection_id'] ?? null);
    }

    public function selectModel(User $user, string $model): void
    {
        $this->requireAllowed($user);

        $this->lock((string) $user->getKey())->block(5, function () use ($user, $model): void {
            $saved = $this->read($user);
            if (! isset($saved['models'][$model])) {
                throw new RuntimeException('The ChatGPT plan model is unavailable.');
            }

            $saved['model'] = $model;
            $this->write($user, $saved);
        });
    }

    public function disconnect(User $user): bool
    {
        $this->requireAllowed($user);

        $token = $this->lock((string) $user->getKey())->block(5, function () use ($user): ?array {
            $saved = $this->read($user);
            if (File::exists($path = $this->path($user)) && ! File::delete($path)) {
                throw new RuntimeException('Unable to delete the ChatGPT plan connection.');
            }

            return $saved;
        });

        if ($token === null) {
            return true;
        }

        try {
            return $this->request()->asForm()->post(config('chatgpt_plan.revoke_url'), [
                'client_id' => $token['client_id'],
                'token' => $token['refresh_token'] ?? $token['access_token'],
                'token_type_hint' => isset($token['refresh_token']) ? 'refresh_token' : 'access_token',
            ])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    public function credentials(int $userId, string $connectionId): ?array
    {
        $owner = $this->searchOwner(User::find($userId));
        if ($owner === null) {
            return null;
        }

        return $this->lock((string) $owner->getKey())->block(5, function () use ($owner, $connectionId): ?array {
            $saved = $this->read($owner);
            if (($saved['connection_id'] ?? null) !== $connectionId || empty($saved['model'])) {
                return null;
            }

            if ($saved['expires_at'] <= now()->timestamp) {
                if (empty($saved['refresh_token'])) {
                    return null;
                }

                $response = $this->request()->asForm()->post(config('chatgpt_plan.token_url'), [
                    'grant_type' => 'refresh_token',
                    'client_id' => $saved['client_id'],
                    'refresh_token' => $saved['refresh_token'],
                    'resource' => config('chatgpt_plan.resource'),
                ]);
                if (! $response->successful()) {
                    return null;
                }

                $tokens = $this->tokens((array) $response->json());
                $tokens['refresh_token'] ??= $saved['refresh_token'];
                $saved = $tokens + $saved;
                $this->write($owner, $saved);
            }

            return ['access_token' => $saved['access_token'], 'model' => $saved['model']];
        });
    }

    private function searchOwner(?User $user): ?User
    {
        if (! $this->available() || ! $user?->hasVerifiedEmail()) {
            return null;
        }
        if ($user->isAdmin()) {
            return $user;
        }

        $ownerEmail = config('chatgpt_plan.test_owner_email');
        if (blank($ownerEmail) || ! in_array(AccountRules::email($user->email), config('chatgpt_plan.test_emails'), true)
            || ! $this->aiEnabled()) {
            return null;
        }

        $owner = User::query()->where('email', $ownerEmail)->first();

        return $owner?->isAdmin() && $owner->hasVerifiedEmail() && AccountRules::email($owner->email) === $ownerEmail ? $owner : null;
    }

    private function aiEnabled(): bool
    {
        return (bool) data_get(AppSettings::new()->integrated_services, IntegratedServices::Ai->value.'.enabled', false);
    }

    private function verifyIdToken(string $idToken, string $clientId, string $nonce): object
    {
        $response = $this->request()->get(config('chatgpt_plan.jwks_url'));
        if (! $response->successful()) {
            throw new RuntimeException('Unable to fetch ChatGPT signing keys.');
        }

        $keys = array_filter((array) $response->json('keys'), fn (array $key): bool => ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig' && in_array('verify', $key['key_ops'] ?? ['verify'], true));
        $claims = JWT::decode($idToken, JWK::parseKeySet(['keys' => $keys], 'RS256'));
        $audience = (array) ($claims->aud ?? []);
        if (($claims->iss ?? null) !== config('chatgpt_plan.issuer')
            || ! in_array($clientId, $audience, true)
            || ((count($audience) > 1 || isset($claims->azp)) && ($claims->azp ?? null) !== $clientId)
            || empty($claims->exp) || empty($claims->sub) || ! is_string($claims->sub)
            || ! is_string($claims->nonce ?? null) || ! hash_equals($nonce, $claims->nonce)) {
            throw new RuntimeException('Unable to verify the ChatGPT account.');
        }

        return $claims;
    }

    private function tokens(array $body): array
    {
        $scopes = preg_split('/\s+/', trim((string) ($body['scope'] ?? ''))) ?: [];
        $lifetime = (int) ($body['expires_in'] ?? 0);
        if (! in_array(self::PLAN_SCOPE, $scopes, true) || ! in_array('resource.invoke', $scopes, true)
            || empty($body['access_token']) || ! is_string($body['access_token']) || $lifetime <= 0
            || strcasecmp((string) ($body['token_type'] ?? ''), 'Bearer') !== 0) {
            throw new RuntimeException('ChatGPT plan use was not authorized.');
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : null,
            'expires_at' => now()->timestamp + $lifetime,
        ];
    }

    private function models(string $accessToken): array
    {
        $response = $this->request()->withToken($accessToken)->get(config('chatgpt_plan.resource').'/models');
        $models = $response->successful() ? $response->json('models', []) : [];
        $models = collect($models)->where('visibility', 'list')
            ->filter(fn (array $model): bool => filled($model['slug'] ?? null) && is_string($model['slug'])
                && is_string($model['display_name'] ?? null))
            ->pluck('display_name', 'slug')->all();
        if ($models === []) {
            throw new RuntimeException('No models are available for this ChatGPT plan.');
        }

        return $models;
    }

    private function hostId(): string
    {
        return $this->lock('host')->block(5, function (): string {
            $path = config('chatgpt_plan.directory').'/host';
            if (! File::exists($path)) {
                File::ensureDirectoryExists(dirname($path), 0700, true);
                File::replace($path, 'urn:uuid:'.Str::uuid(), 0600);
            }

            return trim(File::get($path));
        });
    }

    private function lock(string $name): Lock
    {
        /** @var FileStore $store */
        $store = Cache::store('file')->getStore();

        return $store->lock('chatgpt-plan:'.$name, (int) config('chatgpt_plan.request_timeout_seconds') + 10);
    }

    private function path(User $user): string
    {
        return config('chatgpt_plan.directory').'/'.(int) $user->getKey().'.enc';
    }

    private function read(User $user): ?array
    {
        try {
            $saved = json_decode(Crypt::decryptString(File::get($this->path($user))), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return ($saved['owner'] ?? null) === $this->owner($user) ? $saved : null;
    }

    private function write(User $user, array $data): void
    {
        $path = $this->path($user);
        File::ensureDirectoryExists(dirname($path), 0700, true);
        $data['owner'] = $this->owner($user);
        File::replace($path, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), 0600);
    }

    private function owner(User $user): string
    {
        return hash('sha256', $user->getKey().'|'.$user->email.'|'.(int) $user->auth_version);
    }

    private function requireAllowed(User $user): void
    {
        abort_unless($this->allows($user), 403);
    }
}
