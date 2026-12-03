<div wire:poll.{{ max(1, config('diagnostics.mail_poll_seconds')) }}s="refreshStatus" class="{{ $deliveryId && $status !== 'sent' ? 'account-mail-status account-mail-status-'.$this->level() : 'hidden' }}" role="status" aria-live="polite">
    @if ($deliveryId && $status !== 'sent')
        <p>{{ $this->message() }}</p>
    @endif
</div>
