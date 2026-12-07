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
        $localOrigin = ChatGptPlan::loopbackOrigin($origin);
        $availableLocalOrigin = $localOrigin !== null ? $plan->authorizationOrigin() : null;
        $canTransferChatGpt = $transfer->canTransferInBrowser($user, $origin);
        $oauthOrigin = PersonalAiOAuth::webOrigin();
        $oauthProviders = [];
        foreach (PersonalAiOAuth::CONNECTIONS as $provider => $kind) {
            $connection = $connections->get($kind);
            $credentials = $connection->credentials ?? [];
            $oauthProviders[$provider] = [
                'connected' => filled($credentials['access_token'] ?? null),
                'method' => $kind,
                'canConnect' => $oauthOrigin !== null && $origin === $oauthOrigin && $oauth->configured($provider),
                'canEdit' => $connection !== null && $oauth->usable($connection),
                'settings' => Arr::only($credentials, ['email', 'project_id', 'model', 'models', 'reconnect_required']),
            ];
        }

        return [
            'providerOptions' => array_map(fn (array $provider): string => $provider['name'], config('personal_ai.providers')),
            'keySettings' => Arr::only($key->credentials ?? [], ['provider', 'model', 'models']),
            'methodOptions' => $ai->methodOptions($user),
            'selectedMethod' => $ai->selectedMethod($user),
            'apiAllowed' => $ai->apiAllowed(),
            'isAdmin' => $user->isAdmin(),
            'planEnabled' => $plan->connection($user) !== null,
            'planTransferred' => $canTransferChatGpt && filled($planConnection->credentials['transferred_to'] ?? null),
            'planSignIn' => $plan->modeAt($user, $origin) !== null,
            'localPlanPage' => $availableLocalOrigin !== null && $availableLocalOrigin !== $origin && $plan->allowsLocal($user)
                ? $availableLocalOrigin.self::getUrl(isAbsolute: false, panel: 'admin').'#chatgpt-plan' : null,
            'planSetupSection' => $availableLocalOrigin !== null ? 'local' : 'chatgpt',
            'planSettings' => Arr::only($planConnection->credentials ?? [], ['email', 'model', 'models', 'limit_reached']),
            'canReceiveChatGpt' => $canTransferChatGpt,
            'canExportChatGpt' => $planConnection !== null && $canTransferChatGpt,
            'chatGptPublicKey' => $canTransferChatGpt ? $transfer->existingPublicKey($user) : null,
            'oauthProviders' => $oauthProviders,
        ];
    }
}
