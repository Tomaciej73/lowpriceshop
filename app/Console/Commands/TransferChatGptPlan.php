<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Services\Ai\ChatGptPlan;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class TransferChatGptPlan extends Command
{
    protected $signature = 'cenowiec:chatgpt-plan
        {operation : public-key, export lub import}
        {--admin= : ID administratora}
        {--recipient= : Klucz publiczny docelowej instalacji}';

    protected $description = 'Przenosi autoryzację planu ChatGPT administratora w zaszyfrowanej postaci.';

    public function handle(ChatGptPlan $plan): int
    {
        $admins = User::query()->where('role', Role::Admin)->whereNotNull('email_verified_at');
        if ($id = $this->option('admin')) {
            $admins->whereKey($id);
        }
        $verified = $admins->limit(2)->get();
        $user = $verified->count() === 1 ? $verified->first() : null;
        if ($user === null || ! $plan->allowsLocal($user)) {
            $this->error('Włącz połączenie z planem ChatGPT i wskaż jedno zweryfikowane konto administratora.');

            return self::FAILURE;
        }

        try {
            match ($this->argument('operation')) {
                'public-key' => $this->line(base64_encode(sodium_crypto_box_publickey($this->transferKey()))),
                'export' => $this->exportConnection($plan, $user),
                'import' => $this->importConnection($plan, $user),
                default => throw new RuntimeException('Invalid transfer operation.'),
            };
        } catch (Throwable) {
            $this->error('Transfer nie powiódł się. Sprawdź ważność lokalnego połączenia i klucz publiczny instalacji docelowej.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function exportConnection(ChatGptPlan $plan, User $user): void
    {
        $recipient = base64_decode((string) $this->option('recipient'), true);
        if ($recipient === false || strlen($recipient) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('Invalid recipient public key.');
        }

        $json = json_encode($plan->export($user), JSON_THROW_ON_ERROR);
        $this->line(base64_encode(sodium_crypto_box_seal($json, $recipient)));
    }

    private function importConnection(ChatGptPlan $plan, User $user): void
    {
        $ciphertext = base64_decode(trim((string) stream_get_contents(STDIN, 131_072)), true);
        $json = $ciphertext === false ? false : sodium_crypto_box_seal_open($ciphertext, $this->transferKey());
        if ($json === false || ! is_array($bundle = json_decode($json, true, flags: JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Invalid encrypted connection.');
        }

        $plan->import($user, $bundle);
        $this->info('Połączono plan ChatGPT administratora.');
    }

    private function transferKey(): string
    {
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();

        return $store->lock('chatgpt-plan:transfer-key', 10)->block(5, function (): string {
            $path = config('chatgpt_plan.transfer_key_file');
            if (! File::exists($path)) {
                File::ensureDirectoryExists(dirname($path), 0755, true);
                File::replace($path, Crypt::encryptString(base64_encode(sodium_crypto_box_keypair())), 0600);
            }

            $key = base64_decode(Crypt::decryptString(File::get($path)), true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
                throw new RuntimeException('Invalid local transfer key.');
            }

            return $key;
        });
    }
}
