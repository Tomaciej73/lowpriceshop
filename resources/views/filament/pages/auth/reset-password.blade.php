<x-filament-panels::page.simple>
    <div x-data="accountEmailChallenge(0)">
        <p class="account-auth-description">{{ __('Use the link or one-time code from the email to choose a new password.') }}</p>
        <x-filament-panels::form wire:submit="resetPassword">
            {{ $this->form }}
            <x-filament::button type="submit" class="w-full" wire:loading.attr="disabled">{{ __('Save new password') }}</x-filament::button>
        </x-filament-panels::form>
        <p class="account-auth-description">{{ __('Use :min to :max characters. A longer, unique password is recommended.', ['min' => config('account_security.password_min'), 'max' => config('account_security.password_max')]) }}</p>
        <x-filament::link :href="route('filament.admin.auth.forgot-password')">{{ __('Request a new reset email') }}</x-filament::link>
    </div>
</x-filament-panels::page.simple>
