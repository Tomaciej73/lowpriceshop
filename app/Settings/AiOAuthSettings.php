<?php

namespace App\Settings;

use Spatie\LaravelSettings\Attributes\ShouldBeEncrypted;
use Spatie\LaravelSettings\Settings;

class AiOAuthSettings extends Settings
{
    #[ShouldBeEncrypted]
    public array $connections = [];

    public static function group(): string
    {
        return 'ai_oauth';
    }
}
