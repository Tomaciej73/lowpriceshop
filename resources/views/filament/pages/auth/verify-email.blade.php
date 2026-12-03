<x-filament-panels::page.simple>
    <div x-data="accountEmailChallenge(@js($resendAfter))" @activation-code-sent.window="remaining = $event.detail.seconds">
        @if ($maskedEmail)
            <p class="account-auth-description">{{ $isEmailChange ? __('Confirm your new email address :email. Your current address remains active until confirmation.', ['email' => $maskedEmail]) : __('Confirm the email address :email to activate your account.', ['email' => $maskedEmail]) }}</p>
        @endif
        @if ($this->canVerify())
            @if ($this->requiresPasswordConfirmation())
                <p class="account-auth-description">{{ __('To confirm the address change, enter your current account password. If you also changed your password, enter the new password.') }}</p>
            @else
                <livewire:account-mail-status />
            @endif
            <x-filament-panels::form wire:submit="verify">
                {{ $this->form }}
                <x-filament::button type="submit" class="w-full" wire:loading.attr="disabled">{{ $linkReady ? ($isEmailChange ? __('Confirm email address') : __('Activate account')) : __('Confirm code') }}</x-filament::button>
            </x-filament-panels::form>
            @unless ($this->requiresPasswordConfirmation())
            <div class="account-auth-resend">
                <x-filament::button color="gray" outlined wire:click="resend" x-bind:disabled="remaining > 0" wire:loading.attr="disabled">{{ __('Send a new code') }}</x-filament::button>
                <span x-show="remaining > 0"><span x-text="remaining"></span> {{ __('seconds') }}</span>
            </div>
            @endunless
        @else
            <p class="account-auth-description">{{ __('Sign in to enter your confirmation code. If you are changing your email address, use your current address and current password. The new address will work after confirmation.') }}</p>
            <x-filament::button tag="a" :href="route('filament.admin.auth.login')" class="w-full">{{ __('Sign in') }}</x-filament::button>
        @endif
        <p class="account-auth-description">{{ __('The code is valid for :minutes minutes. Never share it with another person.', ['minutes' => config('account_security.verification_minutes')]) }}</p>
    </div>
</x-filament-panels::page.simple>
