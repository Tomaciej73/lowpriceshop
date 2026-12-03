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
        if ($this->status === 'sent') {
            $this->notifyStatus();
        }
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
            $this->notifyStatus();
        }
    }

    protected function notifyStatus(): void
    {
        Notification::make()->title($this->message())->status($this->level())->duration(5000)->send();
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
            'sent' => __('Email sent. Check your inbox.'),
            'retry' => __('The message could not be sent yet. We will retry automatically.'),
            'failed' => __('We could not send the email. Please try again later.'),
            'cancelled' => __('This message has expired or is no longer needed. Request a new code if necessary.'),
            'processing' => __('Sending your email.'),
            default => __('The message is queued for sending.'),
        };
    }

    public function render()
    {
        return view('components.livewire.account-mail-status');
    }
}
