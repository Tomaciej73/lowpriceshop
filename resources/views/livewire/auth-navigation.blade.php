<div class="auth-nav" data-app-name="{{ config('app.name') }}">
    <x-filament::button tag="a" :href="route('home')" color="gray" outlined size="sm" icon="heroicon-m-arrow-left">
        {{ __('Back to home') }}
    </x-filament::button>
    <livewire:locale-switcher />
</div>
