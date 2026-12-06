<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AiOAuthSettingsPage;
use App\Services\Ai\AiOAuthConfiguration;
use App\Services\Ai\ChatGptPlan;
use App\Services\Ai\PersonalAiOAuth;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

class AiOAuthSettingsController
{
    public function save(Request $request, AiOAuthConfiguration $configuration, string $provider): RedirectResponse
    {
        abort_unless(AiOAuthSettingsPage::canAccess(), 403);
        $enabled = $request->boolean('enabled');
        $rules = ['enabled' => ['required', 'boolean']];
        $messages = [];
        if ($provider === 'local') {
            $rules['loopback_url'] = ['nullable', 'string', 'url', 'max:128', 'regex:~\Ahttp://127\.0\.0\.1(?::[0-9]{1,5})?/?\z~'];
        } else {
            $clientIdPattern = $provider === 'chatgpt' ? ChatGptPlan::CLIENT_ID_PATTERN : '/\A[a-zA-Z0-9._-]+\z/';
            $rules['client_id'] = [Rule::requiredIf($enabled), 'nullable', 'string', 'max:255', 'regex:'.$clientIdPattern];
            if ($provider === 'claude') {
                $rules['credential_source'] = ['required', Rule::in(['panel', 'mounted'])];
                $rules['client_assertion'] = ['nullable', 'string', 'max:16384', 'regex:/\A[!-~]+\z/'];
                $rules['operator_token'] = $rules['client_assertion'];
            } else {
                $rules['client_secret'] = ['nullable', 'string', 'max:4096', 'regex:/\A[!-~]+\z/'];
                if ($provider === 'chatgpt') {
                    $rules['client_authentication'] = ['required', Rule::in(['none', 'client_secret_basic', 'client_secret_post'])];
                    $messages['client_id.required'] = $messages['client_id.regex'] = __('Enter the oaiapp_ client ID issued by OpenAI for this application.');
                }
            }
        }

        $publicInput = $request->only(['enabled', 'loopback_url', 'client_id', 'client_authentication', 'credential_source']);
        $input = Validator::make($request->post(), $rules, $messages);
        if ($input->fails()) {
            return $this->settings($provider)->withErrors($input, $provider)->withInput($publicInput);
        }

        $data = $input->validated();
        $data['enabled'] = $enabled;
        if ($enabled) {
            $effective = array_replace($configuration->get($provider), array_filter($data, fn ($value): bool => $value !== null));
            if ($provider === 'gemini' || ($provider === 'chatgpt' && $effective['client_authentication'] !== 'none')) {
                if (blank($effective['client_secret'])) {
                    return $this->settings($provider)->withErrors(['client_secret' => __('Enter the client secret for this OAuth application.')], $provider)
                        ->withInput($publicInput);
                }
            }
            if ($provider === 'claude' && (! $configuration->hasClaudeCredential($effective, 'client_assertion')
                || ! $configuration->hasClaudeCredential($effective, 'operator_token'))) {
                return $this->settings($provider)->withErrors(['client_assertion' => __('Set both Claude workload credentials to enable OAuth.')], $provider)
                    ->withInput($publicInput);
            }
        }

        foreach (['client_id', 'loopback_url'] as $field) {
            if (isset($rules[$field]) && ! array_key_exists($field, $data)) {
                $data[$field] = null;
            }
        }
        $configuration->save($provider, $data);
        Notification::make()->title(__('OAuth settings saved'))->success()->send();

        return $this->settings($provider);
    }

    public function test(Request $request, ChatGptPlan $plan, PersonalAiOAuth $oauth, string $provider): RedirectResponse
    {
        abort_unless(AiOAuthSettingsPage::canAccess(), 403);
        try {
            $passed = match ($provider) {
                'local' => $plan->allowsLocal($request->user())
                    && ($plan->authorizationOrigin() !== null || PersonalAiOAuth::webOrigin(allowLoopback: false) !== null),
                'chatgpt' => $plan->hostedOrigin() !== null && $this->verifyDiscovery(config('chatgpt_plan')),
                'gemini' => $oauth->configured('gemini') && $this->verifyDiscovery(config('personal_ai.oauth.gemini')),
                'claude' => $oauth->checkClaudeOperator(),
            };
        } catch (Throwable) {
            $passed = false;
        }

        if ($passed) {
            Notification::make()->title(__('Saved OAuth configuration passed the readiness check'))
                ->body(__('Complete a connection in My AI to verify sign-in and test a model.'))->success()->send();
        } else {
            Notification::make()->title(__('OAuth configuration check failed'))
                ->body(__('Check that AI and this connection are enabled and that the saved credentials and address are correct.'))->warning()->send();
        }

        return $this->settings($provider);
    }

    private function verifyDiscovery(array $config): bool
    {
        $response = Http::connectTimeout((int) config('personal_ai.connect_timeout_seconds'))
            ->timeout((int) config('personal_ai.timeout_seconds'))->withoutRedirecting()
            ->acceptJson()->get($config['discovery_url']);

        return $response->successful() && $response->json('authorization_endpoint') === $config['authorize_url']
            && $response->json('token_endpoint') === $config['token_url'];
    }

    private function settings(string $provider): RedirectResponse
    {
        return redirect(AiOAuthSettingsPage::getUrl(panel: 'admin').'#ai-oauth-'.$provider);
    }
}
