<?php

namespace App\Filament\Pages;

use Filament\Pages\Auth\Login as BaseLogin;
use App\Models\User;
use App\Services\Accounts\AccountSecurity;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountRateLimiter;
use Filament\Facades\Filament;
use Filament\Forms\Components\Component;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    use \App\Filament\Traits\AccountFeedback;
    protected static string $layout = 'filament.layouts.auth';

    protected function getEmailFormComponent(): Component
    {
        return parent::getEmailFormComponent()->extraInputAttributes(['tabindex' => 0])
            ->maxLength(config('account_security.email_max'))->rules(AccountRules::emailRules());
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()->extraInputAttributes(['tabindex' => 0])->maxLength(config('account_security.password_max'))
            ->hint(new HtmlString(view('filament.pages.auth.password-reset-link')->render()));
    }

    public function authenticate(): ?LoginResponse
    {
        $this->data['email'] = AccountRules::email(data_get($this->data, 'email'));
        $limits = app(AccountRateLimiter::class);
        $limits->consume('login-ip', config('account_security.limits.auth'), field: 'data.email');
        $data = $this->form->getState();
        $limits->ensureLoginAllowed($data['email']);
        $pending = null;
        $success = Filament::auth()->attemptWhen(
            ['email' => $data['email'], 'password' => $data['password']],
            function (User $user) use (&$pending): bool {
                if (! $user->hasVerifiedEmail()) {
                    $pending = $user;
                    request()->attributes->set('audit.auth_pending_verification', true);

                    return false;
                }

                $allowed = $user->canAccessPanel(Filament::getCurrentPanel());
                if (! $allowed) {
                    request()->attributes->set('audit.auth_access_denied', true);
                }
                return $allowed;
            },
            (bool) ($data['remember'] ?? false),
        );
        if ($pending) {
            $limits->loginSucceeded($data['email']);
            app(AccountSecurity::class)->rememberPending($pending);
            $this->redirect(route('filament.admin.auth.verify-email'));

            return null;
        }
        if (! $success) {
            $limits->loginFailed($data['email']);
            throw ValidationException::withMessages(['data.email' => __('filament-panels::pages/auth/login.messages.failed')]);
        }
        $limits->loginSucceeded($data['email']);
        session()->regenerate();
        if (Filament::auth()->user()->pending_email) {
            app(AccountSecurity::class)->rememberPending(Filament::auth()->user());
            $this->redirect(route('filament.admin.auth.verify-email'));

            return null;
        }

        return app(LoginResponse::class);
    }
}
