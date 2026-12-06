<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->addEncrypted('ai_oauth.connections', []);
    }

    public function down(): void
    {
        $this->migrator->delete('ai_oauth.connections');
    }
};
