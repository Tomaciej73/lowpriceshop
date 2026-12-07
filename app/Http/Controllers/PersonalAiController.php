<?php

namespace App\Http\Controllers;

use App\Exceptions\AiConnectionFailure;
use App\Filament\Pages\PersonalAiSettingsPage;
use App\Models\User;
use App\Models\UserAiConnection;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\PersonalAiOAuth;
use App\Services\Ai\PersonalAiSearch;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class PersonalAiController
{
    private const string PLAN_AUTHORIZATION = 'chatgpt-plan.authorization';

    private const array MODEL_RULES = ['string', 'max:120', 'regex:/\A[a-zA-Z0-9._-]+\z/'];

    public function selectMethod(Request $request, PersonalAiSearch $ai): RedirectResponse
    {
        $user = $request->user();
        $validator = Validator::make($request->post(), [
            'method' => ['required', 'string', Rule::in(array_keys($ai->methodOptions($user)))],
        ]);
        if ($validator->fails()) {
            Notification::make()->title(__('The selected AI connection is currently unavailable.'))->warning()->send();

            return $this->settings()->withErrors($validator);
        }
        $data = $validator->validated();
        $user->forceFill(['personal_ai_method' => $data['method']])->save();
        Notification::make()->title(__('Search connection preference saved'))->success()->send();

        return $this->settings();
    }

    public function testMethod(Request $request, PersonalAiSearch $ai): RedirectResponse
    {
        $user = $request->user();
        $methods = array_diff(array_keys($ai->methodOptions($user)), [UserAiConnection::OFF]);
        $validator = Validator::make($request->post(), ['method' => ['required', 'string', Rule::in($methods)]]);
        if ($validator->fails()) {
            Notification::make()->title(__('Select an available AI connection before testing.'))->warning()->send();

            return $this->settings()->withErrors($validator);
        }
        $data = $validator->validated();
        $result = $ai->test($user, $data['method']);
        if ($result === true) {
            $title = $data['method'] === UserAiConnection::CHATGPT_PLAN
                ? __('ChatGPT completed a web search') : __('The model returned a valid search phrase');
            Notification::make()->title($title)->success()->send();
        } else {
            Notification::make()->title(__('Connection failed'))->body($result)->warning()->send();
        }

        return $this->settings();
    }

    public function saveKey(Request $request, AiModelCatalog $catalog): RedirectResponse
    {
        $user = $request->user();
        $input = $request->post();
        $publicInput = Arr::only($input, ['provider', 'model']);
        $validator = Validator::make($input, [
            'provider' => ['required', 'string', Rule::in(array_keys(config('personal_ai.providers')))],
            'model' => ['nullable', ...self::MODEL_RULES],
            'api_key' => ['nullable', 'string', 'max:2048', 'regex:/\A[!-~]+\z/'],
        ]);
        if ($validator->fails()) {
            Notification::make()->title(__('Check the AI connection settings'))->warning()->send();

            return $this->settings()->withErrors($validator)->withInput($publicInput);
        }

        $data = $validator->validated();
        $connection = $user->aiConnections()->where('kind', UserAiConnection::API_KEY)->first();
        $saved = $connection->credentials ?? [];
        $differentProvider = ($saved['provider'] ?? null) !== $data['provider'];
        $key = $data['api_key'] ?? ($differentProvider ? null : ($saved['api_key'] ?? null));
        if (blank($key)) {
            $message = __('Enter the API key for this provider.');
            Notification::make()->title($message)->warning()->send();

            return $this->settings()->withErrors(['api_key' => $message])->withInput($publicInput);
        }

        $changedKey = $differentProvider || $key !== ($saved['api_key'] ?? null);
        $model = $data['model'] ?? ($changedKey ? null : ($saved['model'] ?? null));
        $models = $changedKey ? [] : ($saved['models'] ?? []);
        try {
            if ($model === null && $models === []) {
                if (! app(PersonalAiSearch::class)->apiAllowed()) {
                    throw new AiConnectionFailure('model_list', 'configuration');
                }
                $models = $catalog->forKey($data['provider'], $key);
            }
            DB::transaction(function () use ($user, $data, $model, $models, $key, $saved, $changedKey, $connection): void {
                User::query()->lockForUpdate()->findOrFail($user->getKey());
                $query = $user->aiConnections()->where('kind', UserAiConnection::API_KEY);
                if ($query->value('revision') !== $connection?->revision) {
                    throw new AiConnectionFailure('save_connection', 'changed');
                }
                $user->aiConnections()->updateOrCreate(['kind' => UserAiConnection::API_KEY], [
                    'revision' => (string) Str::uuid(),
                    'credentials' => [
                        'provider' => $data['provider'], 'model' => $model, 'api_key' => $key, 'models' => $models,
                        'use_in_search' => ! $changedKey && ($saved['use_in_search'] ?? false),
                    ],
                ]);
                if ($changedKey) {
                    $this->clearMethod($user, UserAiConnection::API_KEY);
                }
            });
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, $data['provider'], 'api_key', 'save_connection', $user, $model, $key);

            return $this->settings('personal-ai-key')->withInput($publicInput);
        }

        Notification::make()->title($model === null ? __('Connection saved. Choose a model.') : __('Your AI connection was saved'))->success()->send();

        return $model === null ? $this->settings('personal-ai-key') : $this->settings();
    }

    public function removeKey(Request $request): RedirectResponse
    {
        $user = $request->user();
        DB::transaction(function () use ($user): void {
            User::query()->lockForUpdate()->findOrFail($user->getKey());
            $user->aiConnections()->where('kind', UserAiConnection::API_KEY)->delete();
            $this->clearMethod($user, UserAiConnection::API_KEY);
        });
        Notification::make()->title(__('Your AI connection was removed'))->success()->send();

        return $this->settings();
    }

    public function connectPlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $origin = $request->getSchemeAndHttpHost();
        $mode = $plan->modeAt($request->user(), $origin);
        abort_if($mode === null, 403);
        try {
            [$url, $transaction] = $plan->begin(
                $request->user(),
                $origin.route('personal-ai.plan.callback', absolute: false),
                $mode,
            );
            $request->session()->put(self::PLAN_AUTHORIZATION, $transaction);

            return redirect()->away($url);
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, 'chatgpt', 'plan', 'oauth_start', $request->user());

            return $this->settings('chatgpt-plan');
        }
    }

    public function completePlan(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $settings = $this->settings('chatgpt-plan');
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
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, 'chatgpt', 'plan', 'oauth_callback', $request->user());
        }

        return $settings;
    }

    public function selectPlanModel(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $settings = $this->settings('chatgpt-plan');
        $validator = Validator::make($request->post(), ['model' => ['required', 'string', 'max:120']]);
        if ($validator->fails()) {
            Notification::make()->title(__('Choose a model'))->warning()->send();

            return $settings->withErrors($validator, 'chatgpt');
        }
        $data = $validator->validated();
        try {
            $plan->selectModel($request->user(), $data['model']);
            Notification::make()->title(__('ChatGPT model saved'))->success()->send();
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, 'chatgpt', 'plan', 'model_save', $request->user());
        }

        return $settings;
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
        $rules = ['model' => ['nullable', ...self::MODEL_RULES]];
        if ($provider === 'gemini') {
            $rules['project_id'] = ['required', 'string', 'regex:/\A[a-z][a-z0-9-]{4,28}[a-z0-9]\z/'];
        }
        $validator = Validator::make($request->post(), $rules);
        if ($validator->fails()) {
            Notification::make()->title(__('Check the AI connection settings'))->warning()->send();

            return $this->settings('personal-ai-'.$provider)->withErrors($validator, $provider)
                ->withInput($request->only(['project_id', 'model']));
        }
        $data = $validator->validated();
        try {
            [$url, $transaction] = $oauth->begin(
                $request->user(),
                $provider,
                $origin.route('personal-ai.oauth.callback', $provider, absolute: false),
                $data,
            );
            $request->session()->put('personal-ai.oauth.'.$provider, $transaction);

            return redirect()->away($url);
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, $provider, 'oauth', 'oauth_start', $request->user());

            return $this->settings('personal-ai-'.$provider);
        }
    }

    public function completeOAuth(Request $request, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        $settings = $this->settings('personal-ai-'.$provider);
        $sessionKey = 'personal-ai.oauth.'.$provider;
        if (! $request->session()->has($sessionKey) || ! $request->filled('state')) {
            Notification::make()->title(__('Start the provider sign-in in My AI.'))->warning()->send();

            return $settings;
        }
        $this->oauthOrigin($request, $oauth, $provider);
        try {
            $failure = $oauth->complete($request->user(), $provider, (array) $request->session()->pull($sessionKey), $request->query());
            if ($failure !== null) {
                $failure->writeLog($provider, 'oauth', actorId: $request->user()->getKey());
                Notification::make()->title(__('Account connected. Could not load the models.'))
                    ->body($failure->feedback('oauth').' '.__('Enter the model ID manually').'.')->warning()->send();
            } else {
                Notification::make()->title(__('Your AI OAuth connection is ready'))
                    ->body(__('Select a model and test your connection in My AI.'))->success()->send();
            }
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, $provider, 'oauth', 'oauth_callback', $request->user());
        }

        return $settings;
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
        $settings = $this->settings('personal-ai-'.$provider);
        $validator = Validator::make($request->post(), ['model' => ['required', ...self::MODEL_RULES]]);
        if ($validator->fails()) {
            Notification::make()->title(__('Choose a model'))->warning()->send();

            return $settings->withErrors($validator, $provider);
        }
        $data = $validator->validated();
        try {
            $oauth->selectModel($request->user(), $provider, $data['model']);
            Notification::make()->title(__('AI model saved'))->success()->send();
        } catch (Throwable $failure) {
            $this->notifyFailure($failure, $provider, 'oauth', 'model_save', $request->user(), $data['model']);
        }

        return $settings;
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

    private function notifyFailure(Throwable $exception, string $provider, string $mode, string $stage, User $user, ?string $model = null, ?string $secret = null): void
    {
        $failure = AiConnectionFailure::from($exception, $stage);
        $failure->writeLog($provider, $mode, $model, $user->getKey(), $secret);
        Notification::make()->title(__('Connection failed'))->body($failure->feedback($mode))->warning()->send();
    }

    private function settings(?string $section = null): RedirectResponse
    {
        if ($section !== null) {
            return new RedirectResponse(PersonalAiSettingsPage::getUrl(isAbsolute: false, panel: 'admin').'#'.$section);
        }

        return redirect(PersonalAiSettingsPage::getUrl(panel: 'admin'));
    }
}
