<?php

namespace App\Filament\Traits;

use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

trait AccountFeedback
{
    protected string $accountFeedbackLevel = 'warning';

    public function exception(Throwable $e, $stopPropagation): void
    {
        if (! ($e instanceof ValidationException)) {
            return;
        }
        $reference = Context::get('request_id');
        $message = collect($e->errors())->flatten()->first();
        Notification::make()->title($this->accountFeedbackLevel === 'danger' ? __('The operation could not be completed') : __('Check the form'))
            ->body($message.($reference ? ' '.__('Reference: :id', ['id' => $reference]) : ''))
            ->status($this->accountFeedbackLevel)->send();
        Log::warning('Odrzucono operację konta: sprawdzenie danych lub limit prób.', ['event' => 'account.validation_failed', 'actor_id' => auth()->id(), 'component' => static::class, 'fields' => array_keys($e->errors())]);
    }
}
