<?php

namespace App\Http\Controllers;

use App\Filament\Pages\PersonalAiSettingsPage;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\PersonalAiOAuth;
use App\Services\Ai\PersonalAiSearch;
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

    private const array MODEL_RULES = ['required', 'string', 'max:120', 'regex:/\A[a-zA-Z0-9._-]+\z/'];

    public function selectMethod(Request $request, PersonalAiSearch $ai): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'method' => ['required', 'string', Rule::in(array_keys($ai->methodOptions($user)))],
        ]);
        $user->forceFill(['personal_ai_method' => $data['method']])->save();
        Notification::make()->title(__('Search connection preference saved'))->success()->send();

        return $this->settings();
    }

    public function testMethod(Request $request, PersonalAiSearch $ai): RedirectResponse
    {
        $user = $request->user();
        $methods = array_diff(array_keys($ai->methodOptions($user)), [UserAiConnection::OFF]);
        $data = $request->validate(['method' => ['required', 'string', Rule::in($methods)]]);
        $result = $ai->test($user, $data['method']);
        if ($result === true) {
            Notification::make()->title(__('The model returned a valid search phrase'))->success()->send();
        } else {
            Notification::make()->title(__('Connection failed'))->body($result)->warning()->send();
        }

        return $this->settings();
    }

    public function saveKey(Request $request): RedirectResponse
    {
        $user = $request->user();
        $input = $request->post();
        $publicInput = Arr::only($input, ['provider', 'model']);
        $validator = Validator::make($input, [
            'provider' => ['required', 'string', Rule::in(array_keys(config('personal_ai.providers')))],
            'model' => self::MODEL_RULES,
            'api_key' => ['nullable', 'string', 'max:2048', 'regex:/\A[!-~]+\z/'],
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
                'use_in_search' => $saved['use_in_search'] ?? false,
            ],
        ]);
        Notification::make()->title(__('Your AI connection was saved'))->success()->send();

        return $this->settings();
    }

    public function removeKey(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->aiConnections()->where('kind', UserAiConnection::API_KEY)->delete();
        $this->clearMethod($user, UserAiConnection::API_KEY);
        Notification::make()->title(__('Your AI connection was removed'))->success()->send();

        return $this->settings();
    }

    public function connectPlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $origin = $request->getSchemeAndHttpHost();
        $mode = $plan->modeAt($request->user(), $origin);
        abort_if($mode === null, 403);
        [$url, $transaction] = $plan->begin(
            $request->user(),
            $origin.route('personal-ai.plan.callback', absolute: false),
            $mode,
        );
        $request->session()->put(self::PLAN_AUTHORIZATION, $transaction);

        return redirect()->away($url);
    }

    public function completePlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $settings = new RedirectResponse(PersonalAiSettingsPage::getUrl(isAbsolute: false, panel: 'admin').'#chatgpt-plan');
        if (! $request->session()->has(self::PLAN_AUTHORIZATION) || ! $request->filled('state')) {
            Notification::make()->title(__('Start the connection in My AI by selecting Continue with ChatGPT.'))->warning()->send();

            return $settings;
        }

        $mode = $plan->modeAt($request->user(), $request->getSchemeAndHttpHost());
        abort_if($mode === null, 403);

        try {
            $plan->complete(
                $request->user(),
                (array) $request->session()->pull(self::PLAN_AUTHORIZATION),
                $request->query(),
                $mode,
            );
            Notification::make()->title(__('ChatGPT plan connected'))->success()->send();
        } catch (Throwable) {
            Notification::make()->title(__('Could not connect the ChatGPT plan'))->warning()->send();
        }

        return $settings;
    }

    public function selectPlanModel(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $data = $request->validate(['model' => ['required', 'string', 'max:120']]);
        $plan->selectModel($request->user(), $data['model']);
        Notification::make()->title(__('ChatGPT model saved'))->success()->send();

        return $this->settings();
    }

    public function disconnectPlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $user = $request->user();
        $disconnected = $plan->disconnect($user);
        $this->clearMethod($user, UserAiConnection::CHATGPT_PLAN);
        if ($disconnected) {
            Notification::make()->title(__('ChatGPT plan disconnected'))->success()->send();
        } else {
            Notification::make()->title(__('ChatGPT plan was disconnected in Cenowiec. Check access in ChatGPT settings.'))->warning()->send();
        }

        return $this->settings();
    }

    public function connectOAuth(Request $request, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        $origin = $this->oauthOrigin($request, $oauth, $provider);
        $rules = ['model' => self::MODEL_RULES];
        if ($provider === 'gemini') {
            $rules['project_id'] = ['required', 'string', 'regex:/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/'];
        }
        $data = $request->validateWithBag($provider, $rules);
        try {
            [$url, $transaction] = $oauth->begin(
                $request->user(),
                $provider,
                $origin.route('personal-ai.oauth.callback', $provider, absolute: false),
                $data,
            );
            $request->session()->put('personal-ai.oauth.'.$provider, $transaction);

            return redirect()->away($url);
        } catch (Throwable) {
            Notification::make()->title(__('Could not start the AI OAuth connection'))->warning()->send();

            return $this->settings();
        }
    }

    public function completeOAuth(Request $request, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        $this->oauthOrigin($request, $oauth, $provider);
        try {
            $oauth->complete($request->user(), $provider, (array) $request->session()->pull('personal-ai.oauth.'.$provider), $request->query());
            Notification::make()->title(__('Your AI OAuth connection is ready'))->success()->send();
        } catch (Throwable) {
            Notification::make()->title(__('Could not complete the AI OAuth connection'))->warning()->send();
        }

        return $this->settings();
    }

    public function disconnectOAuth(Request $request, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        $user = $request->user();
        $disconnected = $oauth->disconnect($user, $provider);
        $this->clearMethod($user, PersonalAiOAuth::CONNECTIONS[$provider]);
        Notification::make()->title($disconnected
            ? __('Your AI connection was removed')
            : __('The connection was removed here. Check access in your provider account.'))
            ->status($disconnected ? 'success' : 'warning')->send();

        return $this->settings();
    }

    public function selectOAuthModel(Request $request, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        $data = $request->validateWithBag($provider, ['model' => self::MODEL_RULES]);
        $oauth->selectModel($request->user(), $provider, $data['model']);
        Notification::make()->title(__('AI model saved'))->success()->send();

        return $this->settings();
    }

    private function oauthOrigin(Request $request, PersonalAiOAuth $oauth, string $provider): string
    {
        $origin = PersonalAiOAuth::webOrigin();
        abort_unless($origin !== null && $request->getSchemeAndHttpHost() === $origin && $oauth->configured($provider), 403);

        return $origin;
    }

    private function clearMethod(User $user, string $kind): void
    {
        $user->newQuery()->whereKey($user->getKey())->where('personal_ai_method', $kind)
            ->update(['personal_ai_method' => UserAiConnection::OFF]);
    }

    private function settings(): RedirectResponse
    {
        return redirect(PersonalAiSettingsPage::getUrl(panel: 'admin'));
    }
}
