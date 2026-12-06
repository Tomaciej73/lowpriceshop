<?php

namespace App\Http\Controllers;

use App\Filament\Pages\PersonalAiSettingsPage;
use App\Models\UserAiConnection;
use App\Services\Ai\ChatGptPlan;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class PersonalAiController
{
    private const string PLAN_AUTHORIZATION = 'chatgpt-plan.authorization';

    public function saveKey(Request $request): RedirectResponse
    {
        $user = $request->user();
        $input = $request->post();
        $publicInput = Arr::only($input, ['provider', 'model', 'use_in_search']);
        $validator = Validator::make($input, [
            'provider' => ['required', 'string', Rule::in(array_keys(config('personal_ai.providers')))],
            'model' => ['required', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9._-]+\z/'],
            'api_key' => ['nullable', 'string', 'max:2048', 'regex:/\A[!-~]+\z/'],
            'use_in_search' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->settings()->withErrors($validator)->withInput($publicInput);
        }

        $data = $validator->validated();
        $saved = $user->aiConnections()->where('kind', UserAiConnection::API_KEY)->first()?->credentials;
        $key = $data['api_key'] ?? (($saved['provider'] ?? null) === $data['provider'] ? ($saved['api_key'] ?? null) : null);
        if (blank($key)) {
            return $this->settings()->withErrors(['api_key' => __('Enter the API key for this provider.')])->withInput($publicInput);
        }

        $user->aiConnections()->updateOrCreate(['kind' => UserAiConnection::API_KEY], [
            'revision' => (string) Str::uuid(),
            'credentials' => [
                'provider' => $data['provider'], 'model' => $data['model'], 'api_key' => $key,
                'use_in_search' => (bool) ($data['use_in_search'] ?? false),
            ],
        ]);
        Notification::make()->title(__('Your AI connection was saved'))->success()->send();

        return $this->settings();
    }

    public function removeKey(Request $request): RedirectResponse
    {
        $request->user()->aiConnections()->where('kind', UserAiConnection::API_KEY)->delete();
        Notification::make()->title(__('Your AI connection was removed'))->success()->send();

        return $this->settings();
    }

    public function connectPlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $origin = $this->authorizePlanSignIn($request, $plan);
        [$url, $transaction] = $plan->begin(
            $request->user(),
            $origin.route('personal-ai.plan.callback', absolute: false),
        );
        $request->session()->put(self::PLAN_AUTHORIZATION, $transaction);

        return redirect()->away($url);
    }

    public function completePlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $this->authorizePlanSignIn($request, $plan);

        try {
            $plan->complete(
                $request->user(),
                (array) $request->session()->pull(self::PLAN_AUTHORIZATION),
                $request->query(),
            );
            Notification::make()->title(__('ChatGPT plan connected'))->success()->send();
        } catch (Throwable) {
            Notification::make()->title(__('Could not connect the ChatGPT plan'))->warning()->send();
        }

        return $this->settings();
    }

    public function selectPlanModel(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        abort_unless($plan->allows($request->user()), 403);
        $data = $request->validate(['model' => ['required', 'string', 'max:120'], 'use_in_search' => ['sometimes', 'boolean']]);
        $plan->selectModel($request->user(), $data['model'], (bool) ($data['use_in_search'] ?? false));
        Notification::make()->title(__('ChatGPT model saved'))->success()->send();

        return $this->settings();
    }

    public function disconnectPlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        if ($plan->disconnect($request->user())) {
            Notification::make()->title(__('ChatGPT plan disconnected'))->success()->send();
        } else {
            Notification::make()->title(__('ChatGPT plan was disconnected in Cenowiec. Check access in ChatGPT settings.'))->warning()->send();
        }

        return $this->settings();
    }

    private function authorizePlanSignIn(Request $request, ChatGptPlan $plan): string
    {
        $origin = $plan->authorizationOrigin();
        abort_unless($plan->allows($request->user()) && $origin !== null && $request->getSchemeAndHttpHost() === $origin, 403);

        return $origin;
    }

    private function settings(): RedirectResponse
    {
        return redirect(PersonalAiSettingsPage::getUrl(panel: 'admin'));
    }
}
