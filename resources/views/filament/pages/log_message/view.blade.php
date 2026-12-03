<x-filament-panels::page>
    <x-filament::section class="min-w-0" :heading="__('Event details')" :description="$this->detailsDescription()">
        <x-slot name="headerEnd">
            <x-filament::icon-button
                class="copy-to-clipboard"
                data-clipboard-target="#log-details-json"
                data-copy-notify="1"
                icon="heroicon-m-clipboard-document"
                color="gray"
                size="sm"
                :label="__('Copy JSON')"
                :tooltip="__('Copy JSON')"
            />
        </x-slot>
        <pre class="overflow-x-auto text-sm leading-6" tabindex="0" aria-label="{{ __('Event details') }}"><code id="log-details-json">{{ $this->detailsJson() }}</code></pre>
    </x-filament::section>
</x-filament-panels::page>


