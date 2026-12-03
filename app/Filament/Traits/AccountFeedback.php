<?php

namespace App\Filament\Traits;

use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

trait AccountFeedback
{
    protected string $accountFeedbackLevel = 'warning';

    protected function accountFailure(Throwable $error): array
    {
        $this->accountFeedbackLevel = 'danger';
        $failure = \App\Services\Mail\MailDeliveryFailure::describe($error);
        request()->attributes->set('audit.operation_failure.'.$this->getId(), $failure);
        return $failure;
    }

    public function exception(Throwable $e, $stopPropagation): void
    {
        if (! ($e instanceof ValidationException)) {
            return;
        }
        $message = collect($e->errors())->flatten()->first();
        Notification::make()->title($this->accountFeedbackLevel === 'danger' ? __('The operation could not be completed') : __('Check the form'))
            ->body($message)
            ->status($this->accountFeedbackLevel)->send();
    }
}
