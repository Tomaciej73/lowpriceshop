<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('Your API provider') }}</x-slot>
        <x-slot name="description">{{ __('Use a key from your provider account. Manual searches can use your limit or be billed by that provider.') }}</x-slot>

        <form action="{{ route('personal-ai.key.save') }}" method="POST" class="space-y-4">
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
                    <label class="mb-1 block text-sm font-medium" for="personal-ai-model">{{ __('Model') }}</label>
                    <x-filament::input.wrapper>
                        <x-filament::input id="personal-ai-model" name="model" :value="old('model', $keySettings['model'] ?? '')" maxlength="120" required />
                    </x-filament::input.wrapper>
                    @error('model') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
                <div class="md:col-span-2">
                    <label class="mb-1 block text-sm font-medium" for="personal-ai-key">{{ __('API key') }}</label>
                    <x-filament::input.wrapper>
                        <x-filament::input id="personal-ai-key" name="api_key" type="password" autocomplete="new-password" maxlength="2048" />
                    </x-filament::input.wrapper>
                    @if (filled($keySettings))
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Leave blank to keep the current API key.') }}</p>
                    @endif
                    @error('api_key') <p class="mt-1 text-sm text-danger-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <input type="hidden" name="use_in_search" value="0">
            <label class="flex items-center gap-2 text-sm">
                <x-filament::input.checkbox name="use_in_search" value="1" :checked="(bool) old('use_in_search', $keySettings['use_in_search'] ?? false)" />
                {{ __('Use this provider for manual product searches') }}
            </label>

            <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
        </form>

        @if (filled($keySettings))
            <form action="{{ route('personal-ai.key.remove') }}" method="POST" class="mt-3">
                @csrf
                @method('DELETE')
                <x-filament::button color="gray" type="submit">{{ __('Remove API connection') }}</x-filament::button>
            </form>
        @endif
    </x-filament::section>

    @if ($isAdmin)
        <x-filament::section>
            <x-slot name="heading">{{ __('ChatGPT plan') }}</x-slot>
            <x-slot name="description">{{ __('Use your own ChatGPT plan for eligible manual searches from your administrator account.') }}</x-slot>

            @if (! $planEnabled)
                <p class="text-sm">{{ __('Enable CHATGPT_PLAN_ENABLED to connect the administrator’s plan.') }}</p>
            @else
                <div class="space-y-3">
                    @if (filled($planSettings))
                        <p class="text-sm">{{ __('Connected ChatGPT account') }} {{ $planSettings['email'] ?? __('Verified account') }}</p>
                        @if ($planSettings['limit_reached'] ?? false)
                            <p role="status" class="text-sm text-warning-600 dark:text-warning-400">
                                {{ __('ChatGPT plan usage is paused. Check your limit in ChatGPT and save your selection to resume.') }}
                            </p>
                        @endif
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
                            <input type="hidden" name="use_in_search" value="0">
                            <label class="flex items-center gap-2 text-sm">
                                <x-filament::input.checkbox name="use_in_search" value="1" :checked="(bool) ($planSettings['use_in_search'] ?? false)" />
                                {{ __('Use my ChatGPT plan for manual product searches') }}
                            </label>
                            @if (($planSettings['use_in_search'] ?? false) && ($keySettings['use_in_search'] ?? false))
                                <p class="text-sm">{{ __('Your ChatGPT plan takes priority for your manual searches.') }}</p>
                            @endif
                            <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
                        </form>
                        <form action="{{ route('personal-ai.plan.disconnect') }}" method="POST">
                            @csrf
                            @method('DELETE')
                            <x-filament::button color="gray" type="submit">{{ __('Disconnect ChatGPT plan') }}</x-filament::button>
                        </form>
                    @endif

                    @if ($localSignIn)
                        <form action="{{ route('personal-ai.plan.connect') }}" method="POST">
                            @csrf
                            <x-filament::button color="gray" type="submit">{{ __('Continue with ChatGPT') }}</x-filament::button>
                        </form>
                    @else
                        <p class="text-sm">{{ __('Authorize ChatGPT from your local Cenowiec installation and transfer the connection to this server over SSH.') }}</p>
                    @endif

                    <p class="text-sm">{{ __('To stay within your ChatGPT plan, keep additional app credits disabled in ChatGPT settings.') }}</p>
                    <p class="text-sm">
                        <a class="text-primary-600 dark:text-primary-400 underline" href="{{ config('chatgpt_plan.usage_url') }}" target="_blank" rel="noopener noreferrer">{{ __('Manage ChatGPT usage') }}</a>
                    </p>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
