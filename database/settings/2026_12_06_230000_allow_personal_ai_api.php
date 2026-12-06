<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('app.personal_ai_api_allowed', true);
    }

    public function down(): void
    {
        $this->migrator->delete('app.personal_ai_api_allowed');
    }
};
