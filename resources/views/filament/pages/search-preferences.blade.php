<x-filament-panels::page>
    <x-filament-panels::form wire:submit="save">
        {{ $this->form }}
        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
            {{ __('Save preferences') }}
        </x-filament::button>
    </x-filament-panels::form>
</x-filament-panels::page>
