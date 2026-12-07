<x-filament-panels::page>
    @php
        $planKind = \App\Models\UserAiConnection::CHATGPT_PLAN;
        $keyKind = \App\Models\UserAiConnection::API_KEY;
        $oauthSettings = $isAdmin ? \App\Filament\Pages\AiOAuthSettingsPage::getUrl(isAbsolute: false, panel: 'admin') : null;
    @endphp

    <x-filament::section id="chatgpt-plan">
        <x-slot name="heading">{{ __('ChatGPT plan') }}</x-slot>
        <x-slot name="description">{{ __('Use your ChatGPT plan to search the web for additional sources at the end of a manual product search.') }}</x-slot>

        <div class="space-y-3">
            @if ($planEnabled)
                <p class="text-sm font-medium">{{ __('Connected ChatGPT account') }} {{ $planSettings['email'] ?? __('Verified account') }}</p>
                @if ($planSettings['limit_reached'] ?? false)
                    <p role="status" class="text-sm text-warning-600 dark:text-warning-400">
                        {{ __('ChatGPT plan usage is paused. Check your limit in ChatGPT and save your selection to resume.') }}
                    </p>
                @endif
                <x-ai-connection-actions :method="$planKind" :active="$selectedMethod === $planKind" :test-label="__('Test ChatGPT')" />
            @elseif (! config('cenowiec.ai_enabled'))
                <p class="text-sm">{{ __('AI is disabled for this installation.') }}</p>
            @elseif ($planSignIn)
                @if ($planTransferred)
                    <p role="status" class="text-sm">{{ __('This session was exported. The destination installation can now use and refresh it.') }}</p>
                @endif
                <x-chatgpt-sign-in />
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Sign in to your ChatGPT account on the OpenAI website and confirm access. You will return here automatically.') }}</p>
            @elseif ($localPlanPage !== null)
                <x-filament::button tag="a" :href="$localPlanPage">{{ __('Open local ChatGPT sign-in') }}</x-filament::button>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('OpenAI returns to Cenowiec at 127.0.0.1. Open that address to start sign-in.') }}</p>
            @else
                <p class="text-sm">
                    {{ $planSetupSection === 'local'
                        ? __('Local ChatGPT sign-in is available to the verified administrator.')
                        : __('ChatGPT sign-in will appear here after the administrator enables it for this site.') }}
                </p>
                @if ($oauthSettings !== null)
                    <x-filament::button tag="a" color="gray" :href="$oauthSettings.'#ai-oauth-'.$planSetupSection">{{ __('Set up ChatGPT sign-in') }}</x-filament::button>
                @endif
            @endif

            @if ($canReceiveChatGpt && ! $planEnabled)
                <x-filament::button tag="a" color="gray" href="#chatgpt-transfer">{{ __('Transfer ChatGPT plan') }}</x-filament::button>
            @endif

            @if (filled($planSettings))
                <details class="text-sm">
                    <summary class="cursor-pointer font-medium">{{ __('ChatGPT connection options') }}</summary>
                    <div class="mt-3 space-y-3">
                        @if ($planEnabled)
                            <form action="{{ route('personal-ai.plan.model') }}" method="POST" class="space-y-3">
                                @csrf
                                <label class="block text-sm font-medium" for="chatgpt-plan-model">{{ __('Model') }}</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select id="chatgpt-plan-model" name="model" required>
                                        @foreach ($planSettings['models'] as $model => $label)
                                            <option value="{{ $model }}" @selected($planSettings['model'] === $model)>{{ $label }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                                @error('model', 'chatgpt') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                                <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
                            </form>
                        @endif
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($planSignIn && $planEnabled)
                                <x-chatgpt-sign-in color="gray" />
                            @endif
                            <form action="{{ route('personal-ai.plan.disconnect') }}" method="POST">
                                @csrf
                                @method('DELETE')
                                <x-filament::button color="gray" type="submit">{{ __('Disconnect ChatGPT plan') }}</x-filament::button>
                            </form>
                        </div>
                        @if ($planEnabled)
                            <p>{{ __('To stay within your ChatGPT plan, keep additional app credits disabled in ChatGPT settings.') }}</p>
                            <a class="text-primary-600 dark:text-primary-400 underline" href="{{ config('chatgpt_plan.usage_url') }}" target="_blank" rel="noopener noreferrer">{{ __('Manage ChatGPT usage') }}</a>
                        @endif
                    </div>
                </details>
            @endif
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('AI for product searches') }}</x-slot>
        <x-slot name="description">{{ __('Select one connected account for manual searches or turn AI off. Cenowiec uses only the selected connection.') }}</x-slot>

        <form action="{{ route('personal-ai.method.save') }}" method="POST" class="space-y-3">
            @csrf
            <label class="block text-sm font-medium" for="personal-ai-method">{{ __('Active connection') }}</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="personal-ai-method" name="method" required>
                    @foreach ($methodOptions as $id => $label)
                        <option value="{{ $id }}" @selected($selectedMethod === $id)>{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @error('method') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
            @unless (isset($methodOptions[$selectedMethod]))
                <p class="text-sm text-warning-600">{{ __('The selected AI connection is currently unavailable.') }}</p>
            @endunless
            @if (! config('cenowiec.ai_enabled'))
                <p class="text-sm">{{ __('AI is disabled for this installation.') }}</p>
            @elseif (! $apiAllowed)
                <p class="text-sm">{{ __('The administrator has disabled personally billed AI requests.') }}</p>
            @endif
            <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
            @if (count($methodOptions) > 1)
                <x-filament::button color="gray" type="submit" :formaction="route('personal-ai.method.test')">{{ __('Test model') }}</x-filament::button>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Testing sends one sample request using the chosen provider’s allowance or billing.') }}</p>
            @endif
        </form>
        @if ($isAdmin)
            <x-filament::button class="mt-4" tag="a" color="gray" :href="$oauthSettings">
                {{ __('Configure OAuth connections') }}
            </x-filament::button>
        @endif
    </x-filament::section>

    <x-filament::section id="personal-ai-key" collapsible :collapsed="blank($keySettings) && ! old('provider') && ! $errors->hasAny(['provider', 'model', 'api_key'])">
        <x-slot name="heading">{{ __('Your API provider') }}</x-slot>
        <x-slot name="description">{{ __('Use a key from your provider account. Manual searches can use your limit or be billed by that provider.') }}</x-slot>

        <div class="space-y-4">
            @if (filled($keySettings))
                <p class="text-sm font-medium">{{ __('Connected') }} {{ $providerOptions[$keySettings['provider']] ?? $keySettings['provider'] }}</p>
                <form action="{{ route('personal-ai.key.save') }}" method="POST" class="space-y-2">
                    @csrf
                    <input type="hidden" name="provider" value="{{ $keySettings['provider'] }}">
                    <x-ai-model-field id="personal-ai-key-model" :selected="$keySettings['model'] ?? null" :models="$keySettings['models'] ?? []" />
                    @error('model') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    <x-filament::button type="submit">{{ __('Save model') }}</x-filament::button>
                </form>
                @if (isset($methodOptions[$keyKind]))
                    <x-ai-connection-actions :method="$keyKind" :active="$selectedMethod === $keyKind" :test-label="__('Test API connection')" />
                @endif
            @endif

            @if ($apiAllowed)
                <details @if (blank($keySettings) || old('provider') || $errors->hasAny(['api_key', 'provider'])) open @endif>
                    <summary class="cursor-pointer text-sm font-medium">{{ filled($keySettings) ? __('Change API connection') : __('Connect with an API key') }}</summary>
                    <form action="{{ route('personal-ai.key.save') }}" method="POST" class="mt-3 space-y-3">
                        @csrf
                        <div class="grid gap-4 md:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="personal-ai-provider">{{ __('Provider') }}</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input.select id="personal-ai-provider" name="provider" required>
                                        @foreach ($providerOptions as $id => $label)
                                            <option value="{{ $id }}" @selected(old('provider', $keySettings['provider'] ?? null) === $id)>{{ $label }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                                @error('provider') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="personal-ai-api-key">{{ __('API key') }}</label>
                                <x-filament::input.wrapper>
                                    <x-filament::input id="personal-ai-api-key" name="api_key" type="password" autocomplete="new-password" maxlength="2048" :required="blank($keySettings)" />
                                </x-filament::input.wrapper>
                                @if (filled($keySettings))
                                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Leave blank to keep the current API key.') }}</p>
                                @endif
                                @error('api_key') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <details class="text-sm" @if (old('model')) open @endif>
                            <summary class="cursor-pointer">{{ __('Enter the model ID manually') }}</summary>
                            <x-filament::input.wrapper class="mt-2">
                                <x-filament::input aria-label="{{ __('Model') }}" name="model" :value="old('model')" maxlength="120" />
                            </x-filament::input.wrapper>
                        </details>
                        <x-filament::button type="submit">{{ __('Save connection') }}</x-filament::button>
                    </form>
                </details>
            @endif

            @if (filled($keySettings))
                <form action="{{ route('personal-ai.key.remove') }}" method="POST">
                    @csrf
                    @method('DELETE')
                    <x-filament::button color="gray" type="submit">{{ __('Remove API connection') }}</x-filament::button>
                </form>
            @endif
        </div>
    </x-filament::section>

    @foreach ($oauthProviders as $provider => $oauth)
        <x-filament::section :id="'personal-ai-'.$provider" collapsible :collapsed="! $oauth['connected'] && ! $oauth['canConnect'] && ! $errors->getBag($provider)->any()">
            <x-slot name="heading">{{ $provider === 'gemini' ? __('Gemini OAuth') : __('Claude Platform OAuth (beta)') }}</x-slot>
            <x-slot name="description">{{ $provider === 'gemini'
                ? __('Connect a Google account with access to your Cloud project. Gemini API usage counts against that project.')
                : __('Connect a Claude organization that pays for API usage. Its own billing and spend limits apply.') }}</x-slot>

            <div class="space-y-3">
                @if ($oauth['connected'])
                    <p class="text-sm">{{ __('Connected') }} {{ $oauth['settings']['email'] ?? '' }}</p>
                    @if (isset($oauth['settings']['project_id']))
                        <p class="text-sm">{{ __('Google Cloud project ID') }} <code>{{ $oauth['settings']['project_id'] }}</code></p>
                    @endif
                    @if ($oauth['settings']['reconnect_required'] ?? false)
                        <p role="status" class="text-sm text-warning-600">{{ __('Reconnect this provider to resume searches.') }}</p>
                    @endif
                @endif
                @if ($oauth['canEdit'])
                    <form action="{{ route('personal-ai.oauth.model', $provider) }}" method="POST" class="space-y-2">
                        @csrf
                        <x-ai-model-field :id="$provider.'-oauth-model'" :selected="$oauth['settings']['model'] ?? null" :models="$oauth['settings']['models'] ?? []" />
                        @error('model', $provider) <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        <x-filament::button type="submit">{{ __('Save model') }}</x-filament::button>
                    </form>
                    @if (isset($methodOptions[$oauth['method']]))
                        <x-ai-connection-actions :method="$oauth['method']" :active="$selectedMethod === $oauth['method']"
                            :test-label="$provider === 'gemini' ? __('Test Gemini') : __('Test Claude')" />
                    @endif
                @endif
                @if ($oauth['canConnect'] && (! $oauth['canEdit'] || ($oauth['settings']['reconnect_required'] ?? false)))
                    <form action="{{ route('personal-ai.oauth.connect', $provider) }}" method="POST" class="space-y-3">
                        @csrf
                        @if ($provider === 'gemini')
                            <label class="block text-sm font-medium" for="gemini-project-id">{{ __('Google Cloud project ID') }}</label>
                            <x-filament::input.wrapper>
                                <x-filament::input id="gemini-project-id" name="project_id" :value="old('project_id', $oauth['settings']['project_id'] ?? '')" maxlength="30" required />
                            </x-filament::input.wrapper>
                            @error('project_id', 'gemini') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        @endif
                        <x-filament::button type="submit">{{ $provider === 'gemini' ? __('Continue with Google') : __('Link your Claude organization') }}</x-filament::button>
                    </form>
                @elseif (! $oauth['canConnect'] && ! $oauth['canEdit'])
                    <p class="text-sm">{{ __('OAuth is available after the administrator registers this application with the provider.') }}</p>
                    @if ($oauthSettings !== null)
                        <x-filament::button tag="a" color="gray" :href="$oauthSettings.'#ai-oauth-'.$provider">{{ __('Configure OAuth connections') }}</x-filament::button>
                    @endif
                @endif
                @if ($oauth['connected'])
                    <form action="{{ route('personal-ai.oauth.disconnect', $provider) }}" method="POST">
                        @csrf
                        @method('DELETE')
                        <x-filament::button color="gray" type="submit">{{ __('Disconnect') }}</x-filament::button>
                    </form>
                @endif
            </div>
        </x-filament::section>
    @endforeach

    @if ($canReceiveChatGpt || $canExportChatGpt)
        <x-filament::section id="chatgpt-transfer">
            <x-slot name="heading">{{ __('Transfer ChatGPT plan') }}</x-slot>

            @if ($canReceiveChatGpt)
                <p class="mb-3 text-sm">{{ __('Generate a public key here. In your local Cenowiec, use that key to download an encrypted file, then upload it here.') }}</p>

                @if ($chatGptPublicKey === null)
                    <form action="{{ route('personal-ai.plan.transfer.key') }}" method="POST">
                        @csrf
                        <x-filament::button type="submit">{{ __('Generate public key') }}</x-filament::button>
                    </form>
                @else
                    <div class="space-y-2" x-data="{ copied: false }">
                        <label class="block text-sm font-medium" for="chatgpt-transfer-key">{{ __('Recipient public key') }}</label>
                        <div class="flex flex-wrap items-center gap-2">
                            <x-filament::input.wrapper class="min-w-0 flex-1">
                                <x-filament::input id="chatgpt-transfer-key" :value="$chatGptPublicKey" x-ref="key" x-on:focus="$el.select()" readonly />
                            </x-filament::input.wrapper>
                            <x-filament::button color="gray" type="button" x-on:click="navigator.clipboard.writeText($refs.key.value).then(() => copied = true).catch(() => $refs.key.select())">
                                {{ __('Copy public key') }}
                            </x-filament::button>
                        </div>
                        <p x-cloak x-show="copied" role="status" class="text-sm">{{ __('Public key copied') }}</p>
                    </div>

                    <form action="{{ route('personal-ai.plan.transfer.import') }}" method="POST" enctype="multipart/form-data" class="mt-4 space-y-3">
                        @csrf
                        <label class="block text-sm font-medium" for="chatgpt-transfer-file">{{ __('Encrypted ChatGPT file') }}</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="chatgpt-transfer-file" type="file" name="transfer_file" required />
                        </x-filament::input.wrapper>
                        @error('transfer_file', 'chatgptTransfer') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                        <x-filament::button type="submit">{{ __('Import connection') }}</x-filament::button>
                    </form>
                @endif
            @endif

            @if ($canExportChatGpt)
                <form action="{{ route('personal-ai.plan.transfer.export') }}" method="POST" class="mt-4 space-y-3">
                    @csrf
                    <p class="text-sm">{{ __('Paste the public key from the destination installation. Downloading the encrypted file pauses plan use on this installation.') }}</p>
                    <label class="block text-sm font-medium" for="chatgpt-transfer-recipient">{{ __('Recipient public key') }}</label>
                    <x-filament::input.wrapper>
                        <x-filament::input id="chatgpt-transfer-recipient" name="recipient_key" :value="old('recipient_key')" maxlength="128" required />
                    </x-filament::input.wrapper>
                    @error('recipient_key', 'chatgptTransfer') <p class="text-sm text-danger-600">{{ $message }}</p> @enderror
                    <x-filament::button type="submit">{{ __('Download encrypted file') }}</x-filament::button>
                </form>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
