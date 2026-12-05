<x-filament-panels::page>
    <x-filament-panels::form wire:submit="save">
        {{ $this->form }}
        <div class="flex items-center justify-start">
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                {{ __('Save preferences') }}
            </x-filament::button>
        </div>
    </x-filament-panels::form>
</x-filament-panels::page>
