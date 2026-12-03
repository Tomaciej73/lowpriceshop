<?php

namespace App\Filament\Pages\Auth;

use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountRateLimiter;
use App\Services\Accounts\AccountSecurity;
use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Throwable;
use Filament\Notifications\Notification;
use App\Services\Accounts\AccountMailOutbox;
use App\Services\Mail\MailDeliveryFailure;
use Illuminate\Validation\ValidationException;

class ForgotPassword extends AccountAuthPage
{
    protected static string $view = 'filament.pages.auth.forgot-password';

    #[Locked]
    public bool $requested = false;

    public function mount(): void
    {
        $this->form->fill();
    }

    public function getHeading(): string|Htmlable
    {
        return __('Forgot your password?');
    }

    protected function fields(): array
    {
        return [TextInput::make('email')->label(__('Email'))->required()->email()->maxLength(config('account_security.email_max'))->rules(AccountRules::emailRules())->autofocus()];
    }

    public function requestReset(): void
    {
        $this->data['email'] = AccountRules::email(data_get($this->data, 'email'));
        $data = $this->form->getState();
        app(AccountRateLimiter::class)->consume('password-reset-request', config('account_security.limits.reset'), $data['email'], field: 'data.email');
        // A global configuration failure is identical for every address. Never reveal account existence.
        try {
            app(AccountMailOutbox::class)->ensureMailAvailable();
        } catch (Throwable $e) {
            $this->accountFeedbackLevel = 'danger';
            Log::error('Reset hasła jest niedostępny z powodu konfiguracji poczty.', ['event' => 'account.mail_unavailable', ...MailDeliveryFailure::describe($e)]);
            throw ValidationException::withMessages(['data.email' => __('Email is temporarily unavailable. Please try again later or contact support.')]);
        }
        try {
            Log::info('Przyjęto żądanie resetu hasła.', ['event' => 'account.reset_requested']);
            app(AccountSecurity::class)->requestPasswordReset($data['email']);
        } catch (Throwable $e) {
            Log::error('Nie udało się przygotować wiadomości resetującej hasło.', ['event' => 'account.reset_mail_failed', ...MailDeliveryFailure::describe($e)]);
        }
        session()->put('account.reset_email', Crypt::encryptString($data['email']));
        $this->requested = true;
        Notification::make()->title(__('Request received'))->body(__('If an account with this address exists, we have requested a password reset email.'))->info()->duration(5000)->send();
    }
}
