<x-filament-panels::page.simple>
    <p class="account-auth-description">{{ __('Enter your email address. We will send instructions for setting a new password.') }}</p>
    @if ($requested)
        <p role="status" class="account-auth-status">{{ __('If an account with this address exists, we have requested a password reset email.') }}</p>
        <x-filament::button tag="a" :href="route('filament.admin.auth.reset-password')" color="gray" outlined>{{ __('I already have an email code') }}</x-filament::button>
    @endif
    <x-filament-panels::form wire:submit="requestReset">
        {{ $this->form }}
        <x-filament::button type="submit" class="w-full" wire:loading.attr="disabled">{{ __('Send reset instructions') }}</x-filament::button>
    </x-filament-panels::form>
    <x-filament::link :href="route('filament.admin.auth.login')">{{ __('Back to sign in') }}</x-filament::link>
</x-filament-panels::page.simple>
