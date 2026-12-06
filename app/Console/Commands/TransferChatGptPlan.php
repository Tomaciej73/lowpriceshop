<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\ChatGptPlanTransfer;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class TransferChatGptPlan extends Command
{
    protected $signature = 'cenowiec:chatgpt-plan
        {operation : public-key, export lub import}
        {--admin= : ID administratora}
        {--recipient= : Klucz publiczny docelowej instalacji}';

    protected $description = 'Przenosi autoryzację planu ChatGPT administratora w zaszyfrowanej postaci.';

    public function handle(ChatGptPlan $plan, ChatGptPlanTransfer $transfer): int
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
                'public-key' => $this->line($transfer->createPublicKey($user)),
                'export' => $this->line($transfer->export($user, (string) $this->option('recipient'))),
                'import' => $this->importConnection($transfer, $user),
                default => throw new RuntimeException('Invalid transfer operation.'),
            };
        } catch (Throwable) {
            $this->error('Transfer nie powiódł się. Sprawdź ważność lokalnego połączenia i klucz publiczny instalacji docelowej.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function importConnection(ChatGptPlanTransfer $transfer, User $user): void
    {
        $package = stream_get_contents(STDIN, (int) config('chatgpt_plan.transfer_max_kib') * 1024 + 1);
        $transfer->import($user, (string) $package, allowLegacyKey: true);
        $this->info('Połączono plan ChatGPT administratora.');
    }
}
