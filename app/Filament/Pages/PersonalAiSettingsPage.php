<?php

namespace App\Filament\Pages;

use App\Models\UserAiConnection;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\ChatGptPlanTransfer;
use App\Services\Ai\PersonalAiOAuth;
use App\Services\Ai\PersonalAiSearch;
use Filament\Pages\Page;
use Illuminate\Support\Arr;

class PersonalAiSettingsPage extends Page
{
    protected static string $view = 'filament.pages.personal-ai';

    protected static ?string $slug = 'personal-ai';

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?int $navigationSort = 92;

    public static function getNavigationLabel(): string
    {
        return __('My AI');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Account');
    }

    public function getTitle(): string
    {
        return __('My AI');
    }

    protected function getViewData(): array
    {
        $user = auth()->user();
        $plan = app(ChatGptPlan::class);
        $ai = app(PersonalAiSearch::class);
        $oauth = app(PersonalAiOAuth::class);
        $transfer = app(ChatGptPlanTransfer::class);
        $connections = $user->aiConnections()->get()->keyBy('kind');
        $key = $connections->get(UserAiConnection::API_KEY);
        $planConnection = $connections->get(UserAiConnection::CHATGPT_PLAN);
        $origin = request()->getSchemeAndHttpHost();
        $canReceiveChatGpt = $transfer->canReceiveInBrowser($user, $origin);
        $oauthOrigin = PersonalAiOAuth::webOrigin();
        $planOrigin = PersonalAiOAuth::webOrigin(allowLoopback: false);
        $oauthProviders = [];
        foreach (PersonalAiOAuth::CONNECTIONS as $provider => $kind) {
            $connection = $connections->get($kind);
            $credentials = $connection->credentials ?? [];
            $oauthProviders[$provider] = [
                'connected' => filled($credentials['access_token'] ?? null),
                'canConnect' => $oauthOrigin !== null && $origin === $oauthOrigin && $oauth->configured($provider),
                'canEdit' => $connection !== null && $oauth->usable($connection),
                'settings' => Arr::only($credentials, ['email', 'project_id', 'model', 'reconnect_required']),
                'callback' => $oauthOrigin === null ? null : $oauthOrigin.route('personal-ai.oauth.callback', $provider, absolute: false),
            ];
        }

        return [
            'providerOptions' => array_map(fn (array $provider): string => $provider['name'], config('personal_ai.providers')),
            'keySettings' => Arr::only($key->credentials ?? [], ['provider', 'model']),
            'methodOptions' => $ai->methodOptions($user),
            'selectedMethod' => $ai->selectedMethod($user),
            'apiAllowed' => $ai->apiAllowed(),
            'isAdmin' => $user->isAdmin(),
            'planEnabled' => $plan->connection($user) !== null,
            'planSignIn' => $plan->modeAt($user, $origin) !== null,
            'planCallback' => $planOrigin === null ? null : $planOrigin.route('personal-ai.plan.callback', absolute: false),
            'planSettings' => Arr::only($planConnection->credentials ?? [], ['email', 'model', 'models', 'limit_reached']),
            'canReceiveChatGpt' => $canReceiveChatGpt,
            'canExportChatGpt' => $planConnection !== null && $transfer->canExportInBrowser($user, $origin),
            'chatGptPublicKey' => $canReceiveChatGpt ? $transfer->existingPublicKey($user) : null,
            'oauthProviders' => $oauthProviders,
        ];
    }
}
