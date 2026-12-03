<?php

namespace App\Filament\Pages\Auth;

use App\Models\AccountChallenge;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountRateLimiter;
use App\Services\Accounts\AccountSecurity;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use SensitiveParameter;
use Throwable;

class VerifyEmail extends AccountAuthPage
{
    protected static string $view = 'filament.pages.auth.verify-email';

    #[Locked]
    public bool $linkReady = false;

    #[Locked]
    public string $maskedEmail = '';

    #[Locked]
    public bool $isEmailChange = false;

    public int $resendAfter = 0;

    public function mount(): void
    {
        $this->form->fill();
        $security = app(AccountSecurity::class);
        $user = $security->pendingUser();
        if ($user) {
            $this->isEmailChange = filled($user->pending_email);
            $this->maskedEmail = $security->maskedEmail($user->pending_email ?: $user->email);
            $challenge = AccountChallenge::where('user_id', $user->id)->where('purpose', AccountChallenge::VERIFY)->first();
            $this->resendAfter = $challenge ? max(0, (int) ceil(now()->diffInSeconds($challenge->sent_at->copy()->addSeconds(config('account_security.resend_seconds'))))) : 0;
        }
        $token = $security->readToken(AccountSecurity::VERIFY_TOKEN);
        $challenge = $token !== null ? $security->activeToken(AccountChallenge::VERIFY, $token) : null;
        if ($challenge && (! Filament::auth()->check() || Filament::auth()->id() === $challenge->user_id)) {
            $this->linkReady = true;
            $this->maskedEmail = $security->maskedEmail($challenge->email);
            $this->isEmailChange = filled($challenge->user?->pending_email);
        }
    }

    public function getHeading(): string|Htmlable
    {
        return $this->isEmailChange ? __('Confirm your new email address') : __('Confirm your email address');
    }

    protected function fields(): array
    {
        return [TextInput::make('code')->label(fn (): string => $this->isEmailChange ? __('Confirmation code') : __('Activation code'))->required(fn (): bool => ! $this->linkReady)
            ->rules(fn (): array => $this->linkReady ? [] : AccountRules::codeRules())
            ->visible(fn (): bool => ! $this->linkReady)
            ->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'one-time-code', 'class' => 'account-code-input']),
            TextInput::make('password')->label(__('Current password'))->password()->autocomplete('current-password')
                ->rules(['string'])
                ->maxLength(config('account_security.password_max'))
                ->required(fn (): bool => $this->requiresPasswordConfirmation())
                ->visible(fn (): bool => $this->requiresPasswordConfirmation())
                ->dehydrated(fn (): bool => $this->requiresPasswordConfirmation()),
        ];
    }

    public function canVerify(): bool
    {
        return app(AccountSecurity::class)->pendingUser() !== null || $this->requiresPasswordConfirmation();
    }

    public function requiresPasswordConfirmation(): bool
    {
        $security = app(AccountSecurity::class);
        $token = $this->linkReady ? $security->readToken(AccountSecurity::VERIFY_TOKEN) : null;
        $challenge = $token !== null ? $security->activeToken(AccountChallenge::VERIFY, $token) : null;

        return $challenge !== null && filled($challenge->user?->pending_email)
            && ! Filament::auth()->check() && $security->pendingUser()?->id !== $challenge->user_id;
    }

    public function prepareLink(#[SensitiveParameter] string $token): void
    {
        app(AccountRateLimiter::class)->consume('verify-link', config('account_security.limits.otp'), field: 'data.code');
        $security = app(AccountSecurity::class);
        $this->linkReady = false;
        $challenge = $security->activeToken(AccountChallenge::VERIFY, $token);
        if (! $challenge) {
            throw ValidationException::withMessages(['data.code' => __('This link is invalid or has expired. Request a new code.')]);
        }
        if (Filament::auth()->check() && Filament::auth()->id() !== $challenge->user_id) {
            throw ValidationException::withMessages(['data.code' => __('This link belongs to another account. Sign out and open it again.')]);
        }
        $security->storeToken(AccountSecurity::VERIFY_TOKEN, $token);
        $this->linkReady = true;
        $this->maskedEmail = $security->maskedEmail($challenge->email);
        $this->isEmailChange = filled($challenge->user?->pending_email);
    }

    public function verify(): void
    {
        $this->data['code'] = trim((string) data_get($this->data, 'code', ''));
        $security = app(AccountSecurity::class);
        $user = $security->pendingUser();
        $token = $this->linkReady ? $security->readToken(AccountSecurity::VERIFY_TOKEN) : null;
        $challenge = $token !== null ? $security->activeToken(AccountChallenge::VERIFY, $token) : null;
        if ($this->linkReady && ! $challenge) {
            throw ValidationException::withMessages(['data.code' => __('This link is invalid or has expired. Request a new code.')]);
        }
        if ($this->requiresPasswordConfirmation()) {
            app(AccountRateLimiter::class)->consume('verify-password', config('account_security.limits.login'), userId: $challenge->user_id, field: 'data.password');
            $data = $this->form->getState();
            if (! Hash::check($data['password'], $challenge->user->password)) {
                Log::warning('Odrzucono potwierdzenie zmiany adresu e-mail: nieprawidłowe hasło.', ['event' => 'account.email_change_password_rejected', 'user_id' => $challenge->user_id]);
                throw ValidationException::withMessages(['data.password' => __('The current password is incorrect.')]);
            }
            $user = $challenge->user;
        }
        if (! $user) {
            $this->redirect(route('filament.admin.auth.login'));

            return;
        }
        app(AccountRateLimiter::class)->consume('verify-otp', config('account_security.limits.otp'), userId: $user->id, field: 'data.code');
        $data = $this->form->getState();
        if ($token !== null && $challenge?->user_id !== $user->id) {
            throw ValidationException::withMessages(['data.code' => __('This link is invalid or has expired. Request a new code.')]);
        }
        $wasEmailChange = filled($user->pending_email);
        $result = $security->consume(AccountChallenge::VERIFY, $user, $data['code'] ?? null, $token);
        if ($result['result'] !== 'success') {
            Log::warning('Odrzucono próbę potwierdzenia adresu e-mail.', ['user_id' => $user->id, 'reason' => $result['result']]);
            $message = match ($result['result']) {
                'locked' => __('Too many incorrect codes. Request a new code.'),
                'invalid' => __('The code is incorrect.'),
                'conflict' => __('This email address is no longer available. Choose another address.'),
                default => __('This code has expired. Request a new code.'),
            };
            throw ValidationException::withMessages(['data.code' => $message]);
        }
        Filament::auth()->login($result['user']);
        $this->data['password'] = null;
        session()->regenerate();
        session()->forget([AccountSecurity::PENDING_USER, AccountSecurity::PENDING_VERSION, AccountSecurity::VERIFY_TOKEN, 'url.intended']);
        if ($wasEmailChange) {
            Notification::make()->title(__('Your email address has been changed'))
                ->body(__('Your new email address is confirmed. Use it to sign in and reset your password.'))->success()->duration(5000)->send();
        }
        $this->redirect(route('filament.admin.pages.home-dashboard'));
    }

    public function resend(): void
    {
        $user = app(AccountSecurity::class)->pendingUser();
        if (! $user) {
            $this->redirect(route('filament.admin.auth.login'));

            return;
        }
        app(AccountRateLimiter::class)->consume('verify-resend', config('account_security.limits.otp'), userId: $user->id, field: 'data.code');
        try {
            $remaining = app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);
        } catch (Throwable $e) {
            $this->accountFeedbackLevel = 'danger';
            Log::error('Nie udało się ponownie zlecić wysyłki kodu konta.', ['event' => 'account.resend_failed', 'user_id' => $user->id, ...\App\Services\Mail\MailDeliveryFailure::describe($e)]);
            throw ValidationException::withMessages(['data.code' => __('We could not prepare the activation email. Please try again later.')]);
        }
        if ($remaining > 0) {
            throw ValidationException::withMessages(['data.code' => __('Wait :seconds seconds before requesting another code.', ['seconds' => $remaining])]);
        }
        session()->forget(AccountSecurity::VERIFY_TOKEN);
        $this->linkReady = false;
        $this->resendAfter = config('account_security.resend_seconds');
        $this->dispatch('activation-code-sent', seconds: $this->resendAfter);
        Notification::make()->title($this->isEmailChange ? __('A new confirmation code has been requested.') : __('A new activation code has been requested.'))->body(__('The message is queued for sending.'))->info()->duration(5000)->send();
    }
}
