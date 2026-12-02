<?php

namespace App\Livewire;

use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Services\Accounts\AccountSecurity;
use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AccountMailStatus extends Component
{
    #[Locked]
    public string $status = '';

    #[Locked]
    public ?int $deliveryId = null;

    public function mount(): void
    {
        $this->refreshStatus(false);
    }

    public function refreshStatus(bool $notify = true): void
    {
        $user = app(AccountSecurity::class)->pendingUser();
        $delivery = $user ? AccountMailDelivery::where('user_id', $user->id)
            ->whereHas('challenge', fn ($query) => $query->where('purpose', AccountChallenge::VERIFY))
            ->latest('id')->first() : null;
        $changed = $delivery && ($this->deliveryId !== $delivery->id || $this->status !== $delivery->status);
        $this->deliveryId = $delivery?->id;
        $this->status = $delivery?->status ?? '';
        if ($changed && $notify) {
            Notification::make()->title($this->message())->status($this->level())->send();
        }
    }

    public function level(): string
    {
        return match ($this->status) {
            'sent' => 'success', 'retry', 'cancelled' => 'warning', 'failed' => 'danger', default => 'info',
        };
    }

    public function message(): string
    {
        return match ($this->status) {
            'sent' => __('The mail server accepted the message. Check your inbox and spam folder.'),
            'retry' => __('The message could not be sent yet. We will retry automatically.'),
            'failed' => __('The message could not be sent. Contact support with the delivery reference.'),
            'cancelled' => __('This message has expired or is no longer needed. Request a new code if necessary.'),
            'processing' => __('Sending the message to the mail server.'),
            default => __('The message is queued for sending.'),
        };
    }

    public function render()
    {
        return view('components.livewire.account-mail-status');
    }
}
