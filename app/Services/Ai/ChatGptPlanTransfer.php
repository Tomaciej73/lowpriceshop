<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Models\UserAiConnection;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

class ChatGptPlanTransfer
{
    public function __construct(private ChatGptPlan $plan) {}

    public function canReceiveInBrowser(User $user, string $origin): bool
    {
        return $this->plan->allowsLocal($user) && PersonalAiOAuth::webOrigin(allowLoopback: false) === $origin;
    }

    public function canExportInBrowser(User $user, string $origin): bool
    {
        return $this->plan->allowsLocal($user) && $this->plan->authorizationOrigin() === $origin;
    }

    public function existingPublicKey(User $user): ?string
    {
        abort_unless($this->plan->allowsLocal($user), 403);
        $key = $this->transferKey($user);

        return $key === null ? null : $this->publicPart($key->credentials['keypair']);
    }

    public function createPublicKey(User $user): string
    {
        abort_unless($this->plan->allowsLocal($user), 403);

        return $this->lock($user)->block(5, function () use ($user): string {
            $key = $this->transferKey($user) ?? $user->aiConnections()->create([
                'kind' => UserAiConnection::CHATGPT_TRANSFER_KEY,
                'revision' => (string) Str::uuid(),
                'credentials' => ['keypair' => base64_encode(sodium_crypto_box_keypair())],
            ]);

            return $this->publicPart($key->credentials['keypair']);
        });
    }

    public function export(User $user, string $recipient): string
    {
        $recipient = base64_decode(trim($recipient), true);
        if ($recipient === false || strlen($recipient) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid ChatGPT recipient key.');
        }

        return $this->plan->export($user, $recipient);
    }

    public function import(User $user, string $package, bool $allowLegacyKey = false): void
    {
        abort_unless($this->plan->allowsLocal($user), 403);
        $encrypted = strlen($package) <= (int) config('chatgpt_plan.transfer_max_kib') * 1024
            ? base64_decode(trim($package), true) : false;
        if ($encrypted === false || strlen($encrypted) < SODIUM_CRYPTO_BOX_SEALBYTES) {
            throw new RuntimeException('Invalid ChatGPT transfer package.');
        }

        $this->lock($user)->block(5, function () use ($user, $encrypted, $allowLegacyKey): void {
            $key = $this->transferKey($user);
            $json = $key === null ? false : sodium_crypto_box_seal_open($encrypted, $this->decodeKey($key->credentials['keypair']));
            if ($json === false && $allowLegacyKey && File::isReadable(config('chatgpt_plan.transfer_key_file'))) {
                $legacy = Crypt::decryptString(File::get(config('chatgpt_plan.transfer_key_file')));
                $json = sodium_crypto_box_seal_open($encrypted, $this->decodeKey($legacy));
                $key = null;
            }
            if ($json === false || ! is_array($bundle = json_decode($json, true, flags: JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Invalid ChatGPT transfer package.');
            }

            $this->plan->import($user, $bundle);
            $key?->delete();
        });
    }

    private function publicPart(string $key): string
    {
        return base64_encode(sodium_crypto_box_publickey($this->decodeKey($key)));
    }

    private function decodeKey(string $encoded): string
    {
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
            throw new RuntimeException('Invalid local transfer key.');
        }

        return $key;
    }

    private function transferKey(User $user): ?UserAiConnection
    {
        return $user->aiConnections()->where('kind', UserAiConnection::CHATGPT_TRANSFER_KEY)->first();
    }

    private function lock(User $user): Lock
    {
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();

        return $store->lock('chatgpt-transfer:'.$user->getKey(), (int) config('personal_ai.timeout_seconds') * 2 + 20);
    }
}
