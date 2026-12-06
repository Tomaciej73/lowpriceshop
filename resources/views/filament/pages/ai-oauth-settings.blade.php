<x-filament-panels::page>
    <div class="space-y-2">
        @unless (config('cenowiec.ai_enabled'))
            <p class="text-sm text-warning-600">{{ __('AI is disabled for this installation.') }}</p>
        @endunless
        <p class="text-sm">{{ __('Save the installation settings here. Open My AI to sign in and test a model on your account.') }}</p>
        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\PersonalAiSettingsPage::getUrl(panel: 'admin')">
            {{ __('My AI') }}
        </x-filament::button>
    </div>

    @foreach ($connections as $provider => $saved)
        @php
            $hasErrors = $errors->getBag($provider)->any();
            $heading = match ($provider) {
                'local' => __('Local ChatGPT plan transfer'),
                'chatgpt' => __('Hosted ChatGPT OAuth'),
                'gemini' => __('Gemini OAuth'),
                'claude' => __('Claude Platform OAuth (beta)'),
            };
        @endphp

        <x-filament::section :id="'ai-oauth-'.$provider">
            <x-slot name="heading">{{ $heading }}</x-slot>
            @if ($provider === 'chatgpt')
                <x-slot name="description">{{ __('Public ChatGPT connections require an OpenAI OAuth client approved for ChatGPT plan usage.') }}</x-slot>
                <div class="mb-4 space-y-2 text-sm">
                    <a class="text-primary-600 dark:text-primary-400 underline" href="{{ config('chatgpt_plan.client_registration_url') }}" target="_blank" rel="noopener noreferrer">
                        {{ __('How to request an OpenAI client ID') }}
                    </a>
                    <p>{{ __('Register the redirect URL in OpenAI. Enter the issued client ID and its authentication method below. After saving, open My AI and select Continue with ChatGPT.') }}</p>
                </div>
            @endif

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
                        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Use the HTTP address on 127.0.0.1 to authorize the local installation. A server using HTTPS can receive the encrypted transfer.') }}</p>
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
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
