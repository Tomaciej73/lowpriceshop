<?php

namespace App\Filament\Pages;

use App\Models\UserAiConnection;
use App\Services\Ai\ChatGptPlan;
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
        $key = $user->aiConnections()->where('kind', UserAiConnection::API_KEY)->first();
        $connection = $plan->connection($user);

        return [
            'providerOptions' => array_map(fn (array $provider): string => $provider['name'], config('personal_ai.providers')),
            'keySettings' => Arr::only($key->credentials ?? [], ['provider', 'model', 'use_in_search']),
            'isAdmin' => $user->isAdmin(),
            'planEnabled' => $plan->allows($user),
            'localSignIn' => $plan->allows($user) && request()->getSchemeAndHttpHost() === $plan->authorizationOrigin(),
            'planSettings' => Arr::only($connection->credentials ?? [], ['email', 'model', 'models', 'use_in_search', 'limit_reached']),
        ];
    }
}
