<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InitDatabase extends Command
{
    const COMMAND = 'cenowiec:init-db';

    /**
     * The name and signature of the console command.
     */
    protected $signature = self::COMMAND;

    /**
     * The console command description.
     */
    protected $description = 'Zainicjalizuj bazę danych';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        try {
            DB::connection()->getPdo();
            $hasTables = Schema::hasTable('migrations');
        } catch (Exception $e) {
            $this->getOutput()->error('Połączenie z bazą danych nie powiodło się; sprawdź ustawienia środowiska');

            return self::FAILURE;
        }

        if ($hasTables) {
            $this->getOutput()->info('Baza danych jest już zainicjalizowana');

            $this->components->task('Aktualizacja bazy danych', function () {
                $this->callSilent('migrate', ['--force' => true]);
            });

            // @todo sync stores?
        } else {
            $this->getOutput()->info('Baza danych istnieje, ale nie została zainicjalizowana');

            $this->components->task('Przygotowanie bazy danych', fn () => $this
                ->callSilent('migrate:fresh', ['--force' => true])
            );

            // @pun-ignore-next-line analyse/laravel/no-env-outside-config
            $storeCountry = env('DEFAULT_STORES_COUNTRY');
            $this->components->task('Tworzenie sklepów dla kraju: '.$storeCountry, fn () => $this
                ->callSilent(CreateStores::COMMAND, ['country' => $storeCountry])
            );

        }

        // A previous start may have created tables before account details were supplied.
        // Only seed an administrator when there are no users to avoid changing existing accounts.
        if (User::query()->doesntExist()) {
            // @pun-ignore-next-line analyse/laravel/no-env-outside-config
            $email = env('APP_USER_EMAIL');
            // @pun-ignore-next-line analyse/laravel/no-env-outside-config
            $pass = env('APP_USER_PASSWORD');
            // @pun-ignore-next-line analyse/laravel/no-env-outside-config
            $name = env('APP_USER_NAME');
            if ($email && $pass && $name) {
                $this->line('Tworzenie użytkownika o adresie e-mail: '.$email);
                $this->components->task('Tworzenie użytkownika początkowego', fn () => $this
                    ->createDefaultUser($name, $email, $pass)->exists
                );
            }
        }

        $this->getOutput()->success('Zakończono inicjalizację bazy danych');

        return self::SUCCESS;
    }

    /**
     * Create the initial user for a fresh install.
     *
     * The first user of an install must be an Admin so they can access
     * admin-only features (e.g. the Settings menu). The `role` column
     * defaults to "user", so it is set explicitly here rather than relying
     * on `make:filament-user`, which never sets a role.
     */
    protected function createDefaultUser(string $name, string $email, string $password): User
    {
        $user = User::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => Role::Admin,
        ])->forceFill(['email_verified_at' => now()]);
        $user->save();

        return $user;
    }
}
