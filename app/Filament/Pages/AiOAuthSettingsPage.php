<?php

namespace App\Filament\Pages;

use App\Services\Ai\AiOAuthConfiguration;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\PersonalAiOAuth;
use Filament\Pages\Page;

class AiOAuthSettingsPage extends Page
{
    protected static string $view = 'filament.pages.ai-oauth-settings';

    protected static ?string $slug = 'ai-oauth';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() && auth()->user()->hasVerifiedEmail();
    }

    public function getTitle(): string
    {
        return __('AI OAuth settings');
    }

    protected function getViewData(): array
    {
        $webOrigin = PersonalAiOAuth::webOrigin();
        $publicOrigin = PersonalAiOAuth::webOrigin(allowLoopback: false);
        $localOrigin = app(ChatGptPlan::class)->authorizationOrigin();

        return [
            'connections' => app(AiOAuthConfiguration::class)->forPanel(),
            'callbackUrls' => [
                'local' => $localOrigin === null ? null : $localOrigin.route('personal-ai.plan.callback', absolute: false),
                'chatgpt' => $publicOrigin === null ? null : $publicOrigin.route('personal-ai.plan.callback', absolute: false),
                'gemini' => $webOrigin === null ? null : $webOrigin.route('personal-ai.oauth.callback', 'gemini', absolute: false),
                'claude' => $webOrigin === null ? null : $webOrigin.route('personal-ai.oauth.callback', 'claude', absolute: false),
            ],
        ];
    }
}
