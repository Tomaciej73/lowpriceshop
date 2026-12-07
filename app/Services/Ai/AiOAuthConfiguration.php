<?php

namespace App\Services\Ai;

use App\Settings\AiOAuthSettings;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

class AiOAuthConfiguration
{
    public const array PROVIDERS = ['local', 'chatgpt', 'gemini', 'claude'];

    public const array SECRET_FIELDS = ['client_secret', 'client_assertion', 'operator_token'];

    public function get(string $provider): array
    {
        $settings = app(AiOAuthSettings::class);
        $settings->refresh();

        return $this->effective($provider, $settings->connections[$provider] ?? []);
    }

    public function forPanel(): array
    {
        $settings = app(AiOAuthSettings::class);
        $settings->refresh();
        $providers = [];
        foreach (self::PROVIDERS as $provider) {
            $effective = $this->effective($provider, $settings->connections[$provider] ?? []);
            $providers[$provider] = Arr::only($effective, ['enabled', 'loopback_url', 'client_id', 'client_authentication', 'credential_source']);
            foreach (self::SECRET_FIELDS as $field) {
                $providers[$provider]['has_'.$field] = $provider === 'claude'
                    ? $field !== 'client_secret' && $this->hasClaudeCredential($effective, $field)
                    : filled($effective[$field] ?? null);
            }
        }

        return $providers;
    }

    public function save(string $provider, array $input): void
    {
        foreach (self::SECRET_FIELDS as $field) {
            if (blank($input[$field] ?? null)) {
                unset($input[$field]);
            }
        }
        /** @var DatabaseStore $store */
        $store = Cache::store('database')->getStore();
        $store->lock('ai-oauth:settings', 10)->block(5, function () use ($provider, $input): void {
            $settings = app(AiOAuthSettings::class);
            $settings->refresh();
            $connections = $settings->connections;
            $previous = $connections[$provider] ?? [];
            $credentials = Arr::only($this->effective($provider, $previous), self::SECRET_FIELDS);
            $connections[$provider] = array_replace($credentials, $previous, $input);
            $settings->connections = $connections;
            $settings->save();
        });
    }

    public function hasClaudeCredential(array $configuration, string $field): bool
    {
        if ($configuration['credential_source'] === 'panel') {
            return filled($configuration[$field] ?? null);
        }
        $path = $configuration[$field === 'client_assertion' ? 'assertion_file' : 'operator_token_file'] ?? null;

        return is_string($path) && is_readable($path);
    }

    private function effective(string $provider, array $saved): array
    {
        $defaults = match ($provider) {
            'local' => [
                'enabled' => (bool) (config('chatgpt_plan.enabled') ?? (ChatGptPlan::loopbackOrigin(config('app.url')) !== null)),
                'loopback_url' => config('chatgpt_plan.loopback_url'),
            ],
            'chatgpt' => [
                'client_id' => config('chatgpt_plan.hosted_client_id'),
                'client_secret' => config('chatgpt_plan.hosted_client_secret'),
                'client_authentication' => filled(config('chatgpt_plan.hosted_client_secret')) ? 'client_secret_basic' : 'none',
            ],
            default => config('personal_ai.oauth.'.$provider, []),
        };
        $defaults += ['enabled' => filled($defaults['client_id'] ?? null)];
        if ($provider === 'claude') {
            $defaults['credential_source'] = filled($defaults['assertion_file']) && filled($defaults['operator_token_file']) ? 'mounted' : 'panel';
        }

        return array_replace($defaults, $saved);
    }
}
