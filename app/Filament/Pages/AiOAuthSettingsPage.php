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
        $plan = app(ChatGptPlan::class);
        $hostedOrigin = $plan->hostedOrigin();
        $localOrigin = $plan->authorizationOrigin();
        $origin = request()->getSchemeAndHttpHost();
        $personalPage = PersonalAiSettingsPage::getUrl(isAbsolute: false, panel: 'admin');
        $oauth = app(PersonalAiOAuth::class);
        $connections = app(AiOAuthConfiguration::class)->forPanel();

        return [
            'connections' => $publicOrigin === null ? $connections : ['chatgpt' => $connections['chatgpt']] + $connections,
            'hostedOrigin' => $hostedOrigin,
            'canConnectHostedPlan' => $hostedOrigin === $origin,
            'localPlanPage' => ChatGptPlan::loopbackOrigin($origin) !== null && $localOrigin !== null && $plan->allowsLocal(auth()->user())
                ? $localOrigin.$personalPage.'#chatgpt-plan' : null,
            'hostedPlanPage' => $hostedOrigin === null ? null : $hostedOrigin.$personalPage.'#chatgpt-plan',
            'providerLinks' => $webOrigin === null ? [] : array_filter([
                'gemini' => $oauth->configured('gemini') ? $webOrigin.$personalPage.'#personal-ai-gemini' : null,
                'claude' => $oauth->configured('claude') ? $webOrigin.$personalPage.'#personal-ai-claude' : null,
            ]),
            'isPublicInstallation' => $publicOrigin !== null,
            'isPrivatePlanInstallation' => ChatGptPlan::loopbackOrigin(config('app.url')) !== null,
            'callbackUrls' => [
                'local' => null,
                'chatgpt' => $publicOrigin === null ? null : $publicOrigin.route('personal-ai.plan.callback', absolute: false),
                'gemini' => $webOrigin === null ? null : $webOrigin.route('personal-ai.oauth.callback', 'gemini', absolute: false),
                'claude' => $webOrigin === null ? null : $webOrigin.route('personal-ai.oauth.callback', 'claude', absolute: false),
            ],
        ];
    }
}
