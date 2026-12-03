<x-filament-panels::page>
    <x-filament::section :heading="__('Who did what')">
        <div class="grid gap-6 md:grid-cols-2">
            @foreach (['actor' => __('Initiator'), 'subject' => __('Account concerned')] as $kind => $heading)
                @if (is_array($person = data_get($this->audit, $kind)))
                    <div class="min-w-0 space-y-3" data-audit-identity="{{ $kind }}">
                        <h3 class="font-semibold text-gray-950 dark:text-white">{{ $heading }}</h3>
                        <p class="break-words text-sm text-gray-950 dark:text-white">{{ $this->identityLabel($person) }}{{ isset($person['id']) ? ' (#'.$person['id'].')' : '' }}</p>
                        <dl class="space-y-2 text-sm">
                            @foreach (['name' => __('Display name'), 'full_name' => __('Full name'), 'email' => __('Email'), 'phone' => __('Phone number')] as $field => $label)
                                <div class="grid grid-cols-2 gap-3">
                                    <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                                    <dd class="break-words text-gray-950 dark:text-white">{{ filled($person[$field] ?? null) ? $person[$field] : __('Not provided') }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endif
            @endforeach
            <div class="min-w-0 space-y-3" data-audit-outcome>
                <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('Action and outcome') }}</h3>
                <p class="break-words text-sm text-gray-950 dark:text-white">{{ \App\Services\Localization\UiMessage::render(data_get($this->audit, 'intent.description')) }}</p>
                <x-filament::badge :color="match(data_get($this->audit, 'result.status')) { 'succeeded' => 'success', 'failed' => 'danger', 'rejected', 'blocked' => 'warning', default => 'gray' }">{{ $this->resultLabel() }}</x-filament::badge>
                <p class="break-words text-sm text-gray-600 dark:text-gray-400">{{ data_get($this->audit, 'result.description') }}</p>
            </div>
        </div>
        @if ($this->usesCurrentProfile())
            <p class="mt-6 text-sm text-gray-600 dark:text-gray-400" data-audit-identity-note>{{ __('Missing identity fields in this older entry come from the current profile. They may differ from the data at the time of the event. The stored entry has not been changed.') }}</p>
        @endif
    </x-filament::section>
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


