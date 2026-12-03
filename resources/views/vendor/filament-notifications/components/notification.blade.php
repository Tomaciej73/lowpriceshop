@props(['notification'])

@php
    $isToast = $this instanceof \Filament\Notifications\Livewire\Notifications;
    $notificationData = $notification->toArray();
    $toastDuration = max(1, (int) config('cenowiec.toast_duration_ms'));
    if ($isToast) {
        $notificationData['duration'] = $toastDuration;
    }
@endphp

<div
    x-data="notificationComponent({ notification: @js($notificationData) })"
    @if ($isToast)
        data-toast-duration="{{ $toastDuration }}"
        x-init="clearTimeout(durationTimeout); durationTimeout = setTimeout(() => close(), {{ $toastDuration }})"
    @endif
    {{
        $attributes
            ->merge([
                'wire:key' => "{$this->getId()}.notifications.{$notification->getId()}",
                'x-on:close-notification.window' => "if (\$event.detail.id == '{$notification->getId()}') close()",
            ], escape: false)
            ->class(['pointer-events-auto invisible'])
    }}
>
    {{ $slot }}
</div>
