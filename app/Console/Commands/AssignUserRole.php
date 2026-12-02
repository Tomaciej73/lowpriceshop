<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\PromptsForMissingInput;

use function Laravel\Prompts\search;
use function Laravel\Prompts\select;

class AssignUserRole extends Command implements PromptsForMissingInput
{
    const COMMAND = 'user:assign-role';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND.' {email : Adres e-mail użytkownika}'.
        ' {role : Rola do przypisania użytkownikowi}';

    /**
     * The console command description.
     */
    protected $description = 'Przypisz rolę użytkownikowi o podanym adresie e-mail';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = $this->argument('email');
        $role = Role::tryFrom($this->argument('role'));

        if ($role === null) {
            $validRoles = implode(', ', array_column(Role::cases(), 'value'));
            $this->components->error("Nieprawidłowa rola '{$this->argument('role')}'. Dostępne role: {$validRoles}.");

            return self::FAILURE;
        }

        $user = User::whereEmail($email)->first();

        if ($user === null) {
            $this->components->error("Nie znaleziono użytkownika o adresie e-mail '{$email}'.");

            return self::FAILURE;
        }

        $user->update(['role' => $role]);

        $this->components->info("Przypisano rolę '{$role->value}' użytkownikowi {$user->email}.");

        return self::SUCCESS;
    }

    /**
     * Prompt for any missing arguments interactively.
     *
     * @return array<string, \Closure>
     */
    protected function promptForMissingArgumentsUsing(): array
    {
        return [
            'email' => fn () => search(
                label: 'Któremu użytkownikowi przypisać rolę?',
                options: fn (string $value) => User::query()
                    ->when($value !== '', fn ($query) => $query
                        ->where('email', 'like', "%{$value}%")
                        ->orWhere('name', 'like', "%{$value}%")
                    )
                    ->orderBy('name')
                    ->limit(10)
                    ->get()
                    ->mapWithKeys(fn (User $user) => [$user->email => "{$user->name} ({$user->email})"])
                    ->all(),
                placeholder: 'Szukaj po nazwie lub adresie e-mail',
            ),
            'role' => fn () => select(
                label: 'Którą rolę przypisać?',
                options: collect(Role::cases())
                    ->mapWithKeys(fn (Role $role) => [$role->value => $role->name])
                    ->all(),
            ),
        ];
    }
}
