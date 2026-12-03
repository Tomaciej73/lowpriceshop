<?php

namespace App\Filament\Pages\Auth;

use App\Models\AccountChallenge;
use App\Models\User;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountRateLimiter;
use App\Services\Accounts\AccountSecurity;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;

class ResetPassword extends AccountAuthPage
{
    protected static string $view = 'filament.pages.auth.reset-password';

    #[Locked]
    public bool $linkReady = false;

    public function mount(): void
    {
        $security = app(AccountSecurity::class);
        $this->form->fill(['email' => $security->readToken('account.reset_email')]);
        $token = $security->readToken(AccountSecurity::RESET_TOKEN);
        $this->linkReady = $token !== null && $security->activeToken(AccountChallenge::RESET, $token) !== null;
    }

    public function getHeading(): string|Htmlable
    {
        return __('Set a new password');
    }

    protected function fields(): array
    {
        return [
            TextInput::make('email')->label(__('Email'))->email()->maxLength(config('account_security.email_max'))
                ->required(fn (): bool => ! $this->linkReady)->visible(fn (): bool => ! $this->linkReady),
            TextInput::make('code')->label(__('Email code'))->required(fn (): bool => ! $this->linkReady)
                ->rules(fn (): array => $this->linkReady ? [] : AccountRules::codeRules())->visible(fn (): bool => ! $this->linkReady)
                ->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'class' => 'account-code-input']),
            TextInput::make('password')->label(__('New password'))->password()->revealable()->required()->rules(AccountRules::passwordRules())->same('passwordConfirmation'),
            TextInput::make('passwordConfirmation')->label(__('Confirm password'))->password()->revealable()->required()->same('password')->dehydrated(false),
        ];
    }

    public function prepareLink(#[SensitiveParameter] string $token): void
    {
        app(AccountRateLimiter::class)->consume('reset-link', config('account_security.limits.reset'), field: 'data.code');
        $security = app(AccountSecurity::class);
        if (! $security->activeToken(AccountChallenge::RESET, $token)) {
            throw ValidationException::withMessages(['data.code' => __('This link is invalid or has expired. Request a new code.')]);
        }
        $security->storeToken(AccountSecurity::RESET_TOKEN, $token);
        $this->linkReady = true;
    }

    public function resetPassword(): void
    {
        $this->data['code'] = trim((string) data_get($this->data, 'code', ''));
        $this->data['email'] = AccountRules::email(data_get($this->data, 'email'));
        $data = $this->form->getState();
        $security = app(AccountSecurity::class);
        $token = $this->linkReady ? $security->readToken(AccountSecurity::RESET_TOKEN) : null;
        $user = $token === null ? User::where('email', $data['email'] ?? '')->first() : $security->activeToken(AccountChallenge::RESET, $token)?->user;
        app(AccountRateLimiter::class)->consume('password-reset-consume', config('account_security.limits.reset'), email: $data['email'] ?? null, userId: $user?->id, field: 'data.code');
        $result = $security->consume(AccountChallenge::RESET, $user, $data['code'] ?? null, $token, $data['password']);
        if ($result['result'] !== 'success') {
            throw ValidationException::withMessages(['data.code' => __('This code or link is invalid, expired or has reached its attempt limit. Request a new reset email.')]);
        }
        Filament::auth()->logout();
        session()->invalidate();
        session()->regenerateToken();
        Notification::make()->title(__('Your password has been changed. Please sign in again.'))->success()->duration(5000)->send();
        $this->redirect(route('filament.admin.auth.login'));
    }
}
