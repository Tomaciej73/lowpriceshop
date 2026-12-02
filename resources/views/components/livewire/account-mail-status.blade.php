<div wire:poll.{{ max(1, config('diagnostics.mail_poll_seconds')) }}s="refreshStatus" class="{{ $deliveryId ? 'account-mail-status account-mail-status-'.$this->level() : 'hidden' }}" role="status" aria-live="polite">
    @if ($deliveryId)
        <p>{{ $this->message() }}</p>
        <small>{{ __('Delivery reference: :id', ['id' => $deliveryId]) }}</small>
    @endif
</div>
