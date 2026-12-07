<x-filament-panels::page>
    <div class="space-y-2">
        @unless (config('cenowiec.ai_enabled'))
            <p class="text-sm text-warning-600">{{ __('AI is disabled for this installation.') }}</p>
        @endunless
        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\PersonalAiSettingsPage::getUrl(isAbsolute: false, panel: 'admin')">
            {{ __('My AI') }}
        </x-filament::button>
    </div>

    @foreach ($connections as $provider => $saved)
        @php
            $hasErrors = $errors->getBag($provider)->any();
            $heading = match ($provider) {
                'local' => __('Local ChatGPT sign-in and transfer'),
                'chatgpt' => __('Hosted ChatGPT OAuth'),
                'gemini' => __('Gemini OAuth'),
                'claude' => __('Claude Platform OAuth (beta)'),
            };
        @endphp

        <x-filament::section :id="'ai-oauth-'.$provider">
            <x-slot name="heading">{{ $heading }}</x-slot>
            @if ($provider === 'chatgpt')
                <div class="mb-4 space-y-3 text-sm">
                    @if ($hostedOrigin !== null)
                        <p>{{ __('The button in My AI opens sign-in to the user’s own ChatGPT account.') }}</p>
                        @if ($canConnectHostedPlan)
                            <x-chatgpt-sign-in />
                        @else
                            <x-filament::button tag="a" :href="$hostedPlanPage">{{ __('Open My AI at the registered address') }}</x-filament::button>
                        @endif
                    @elseif ($isPublicInstallation && filled($saved['client_id']))
                        <p>{{ __('Review the saved client details and enable ChatGPT sign-in in the settings below.') }}</p>
                    @elseif ($isPublicInstallation)
                        <p>{{ __('Register Cenowiec once with OpenAI for ChatGPT plan usage. Copy the redirect URL from the settings below, then enter the client details issued by OpenAI.') }}</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::button color="gray" tag="a" :href="config('chatgpt_plan.client_registration_url')" target="_blank" rel="noopener noreferrer">{{ __('How to request an OpenAI client ID') }}</x-filament::button>
                            <x-filament::button color="gray" tag="a" :href="config('chatgpt_plan.interest_url')" target="_blank" rel="noopener noreferrer">{{ __('Request access from OpenAI') }}</x-filament::button>
                        </div>
                    @else
                        <p>{{ __('Public ChatGPT sign-in requires the HTTPS address of this Cenowiec installation.') }}</p>
                    @endif
                </div>
            @elseif ($provider === 'local')
                <div class="mb-4 space-y-3 text-sm">
                    @if ($isPrivatePlanInstallation)
                        <p>{{ __('Local sign-in creates a client ID automatically. Open My AI at the local address and select Continue with ChatGPT.') }}</p>
                    @else
                        <p>{{ __('Private ChatGPT sign-in requires a Cenowiec installation bound to loopback.') }}</p>
                    @endif
                    @if ($localPlanPage !== null)
                        <x-filament::button tag="a" :href="$localPlanPage">{{ __('Open local ChatGPT sign-in') }}</x-filament::button>
                    @endif
                </div>
            @elseif (isset($providerLinks[$provider]))
                <x-filament::button class="mb-4" tag="a" :href="$providerLinks[$provider]">
                    {{ __('Connect your account in My AI') }}
                </x-filament::button>
            @endif

            @if ($provider !== 'local' || $isPrivatePlanInstallation)
            <details class="text-sm" @if ($hasErrors) open @endif>
                <summary class="cursor-pointer font-medium">{{ $provider === 'local' ? __('Local connection settings') : __('OAuth client settings') }}</summary>
                <div class="mt-4">
                    @if ($callbackUrls[$provider] !== null)
                        <div class="mb-4 space-y-1" x-data="{ copied: false }">
                            <label class="block text-sm font-medium" for="{{ $provider }}-oauth-redirect-url">{{ __('Registered redirect URL') }}</label>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::input.wrapper class="min-w-0 flex-1">
                                    <x-filament::input id="{{ $provider }}-oauth-redirect-url" :value="$callbackUrls[$provider]" x-ref="url" x-on:focus="$el.select()" readonly />
                                </x-filament::input.wrapper>
                                <x-filament::button color="gray" type="button" x-on:click="navigator.clipboard.writeText($refs.url.value).then(() => copied = true).catch(() => $refs.url.select())">
                                    {{ __('Copy redirect URL') }}
                                </x-filament::button>
                            </div>
                            <p x-cloak x-show="copied" role="status" class="text-sm">{{ __('Redirect URL copied') }}</p>
                        </div>
                    @endif

                    <form action="{{ route('ai-oauth.save', $provider) }}" method="POST" class="space-y-4">
                        @csrf
                        <input type="hidden" name="enabled" value="0">
                        <label class="flex items-center gap-2 text-sm font-medium">
                            <x-filament::input.checkbox name="enabled" value="1" :checked="$hasErrors ? (bool) old('enabled') : $saved['enabled']" />
                            {{ __('Enabled') }}
                        </label>
                        @error('enabled', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror

                        @if ($provider === 'local')
                            <div class="space-y-1">
                                <label class="block text-sm font-medium" for="chatgpt-loopback-url">{{ __('Local Cenowiec URL') }}</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input id="chatgpt-loopback-url" name="loopback_url" type="url" :value="$hasErrors ? old('loopback_url') : $saved['loopback_url']" />
                                </x-filament::input.wrapper>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Use the HTTP address on 127.0.0.1. On a private server, open that address through an SSH tunnel to transfer the connection.') }}</p>
                                @error('loopback_url', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                            </div>
                        @else
                            <div class="space-y-1">
                                <label class="block text-sm font-medium" for="{{ $provider }}-oauth-client-id">{{ __('OAuth client ID') }}</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input id="{{ $provider }}-oauth-client-id" name="client_id" :value="$hasErrors ? old('client_id') : $saved['client_id']" maxlength="255" />
                                </x-filament::input.wrapper>
                                @error('client_id', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                            </div>

                            @if ($provider === 'chatgpt')
                                <div class="space-y-1">
                                    <label class="block text-sm font-medium" for="chatgpt-authentication">{{ __('OAuth client authentication') }}</label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select id="chatgpt-authentication" name="client_authentication">
                                            <option value="none" @selected(($hasErrors ? old('client_authentication') : $saved['client_authentication']) === 'none')>{{ __('Public client') }}</option>
                                            <option value="client_secret_basic" @selected(($hasErrors ? old('client_authentication') : $saved['client_authentication']) === 'client_secret_basic')>{{ __('Confidential client (Basic authentication)') }}</option>
                                            <option value="client_secret_post" @selected(($hasErrors ? old('client_authentication') : $saved['client_authentication']) === 'client_secret_post')>{{ __('Confidential client (form authentication)') }}</option>
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                    @error('client_authentication', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                </div>
                            @endif

                            @if ($provider === 'claude')
                                <div class="space-y-1">
                                    <label class="block text-sm font-medium" for="claude-credential-source">{{ __('Claude credential source') }}</label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select id="claude-credential-source" name="credential_source">
                                            <option value="panel" @selected(($hasErrors ? old('credential_source') : $saved['credential_source']) === 'panel')>{{ __('Credentials entered here') }}</option>
                                            <option value="mounted" @selected(($hasErrors ? old('credential_source') : $saved['credential_source']) === 'mounted')>{{ __('Mounted workload credential files') }}</option>
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                    @error('credential_source', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                </div>
                            @endif
                            @php
                                $secrets = $provider === 'claude'
                                    ? ['client_assertion' => __('Workload client assertion'), 'operator_token' => __('Claude operator access token')]
                                    : ['client_secret' => __('OAuth client secret')];
                            @endphp
                            @foreach ($secrets as $field => $label)
                                <div class="space-y-1">
                                    <label class="block text-sm font-medium" for="{{ $provider }}-{{ $field }}">{{ $label }}</label>
                                    <x-filament::input.wrapper>
                                        <x-filament::input id="{{ $provider }}-{{ $field }}" name="{{ $field }}" type="password" autocomplete="new-password" />
                                    </x-filament::input.wrapper>
                                    @if ($saved['has_'.$field])
                                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Leave blank to keep the current credential.') }}</p>
                                    @endif
                                    @error($field, $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                            @if ($provider === 'claude')
                                <p class="text-sm">{{ __('Claude workload credentials expire. Renew credentials entered here or use files refreshed by your identity provider.') }}</p>
                            @endif
                        @endif

                        <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
                    </form>
                    <form action="{{ route('ai-oauth.test', $provider) }}" method="POST" class="mt-3">
                        @csrf
                        <x-filament::button color="gray" type="submit">{{ __('Check saved OAuth configuration') }}</x-filament::button>
                    </form>
                </div>
            </details>
            @endif
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
