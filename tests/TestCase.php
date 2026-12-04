<?php

namespace Tests;

use App\Services\Helpers\SettingsHelper;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;

abstract class TestCase extends BaseTestCase
{
    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        parent::actingAs($user, $guard);
        $this->withSession(['account.auth_version' => (int) $user->auth_version]);

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Reserved test domains are served by Http::fake, never by public DNS.
        $this->app->bind(\App\Rules\PublicHttpUrl::class, fn () => new class extends \App\Rules\PublicHttpUrl
        {
            protected function resolveHostIps(string $host): array
            {
                $fixtureHost = str_ends_with($host, '.test') || collect(['example.com', 'example.net', 'example.org'])
                    ->contains(fn ($reserved) => $host === $reserved || str_ends_with($host, '.'.$reserved));
                return $fixtureHost ? ['1.1.1.1'] : parent::resolveHostIps($host);
            }
        });

        // Prevent issues with test variables no being used.
        Artisan::call('config:clear');

        // Ensure we're always using the test database.
        config()->set('database.connections.mariadb.host', 'tests_db');

        // Drop any cached settings instance so each test loads settings fresh
        // from the migrated database. A singleton loaded before the settings
        // rows exist marks them as "default-loaded", which makes a later
        // AppSettings::save() throw MissingSettings.
        app()->forgetInstance(AppSettings::class);

        // SettingsHelper keeps settings in a static property, which survives
        // between tests in the same process. Clear it so one test's settings
        // (for example an AI provider) do not leak into the next test.
        SettingsHelper::$settings = null;
    }
}
