<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use App\Models\User;
use App\Models\AccountChallenge;
use App\Services\Accounts\AccountSecurity;
use App\Services\Accounts\AccountRateLimiter;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountMailOutbox;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\RegistrationResponse;
use Filament\Pages\Auth\Register as BaseRegister;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use SensitiveParameter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class Register extends BaseRegister
{
    use \App\Filament\Traits\AccountFeedback;
    protected static string $layout = 'filament.layouts.auth';

    public function mount(): void
    {
        abort_unless(config('cenowiec.registration_enabled'), 404);
        parent::mount();
    }

    public function register(): ?RegistrationResponse
    {
        abort_unless(config('cenowiec.registration_enabled'), 404);

        if (is_string(data_get($this->data, 'email'))) {
            $this->data['email'] = Str::lower(trim($this->data['email']));
        }

        $limits = app(AccountRateLimiter::class);
        $limits->consume('signup-ip', config('account_security.limits.auth'), field: 'data.email');
        $data = $this->form->getState();
        $limits->consume('signup', config('account_security.limits.otp'), $data['email'], field: 'data.email');
        try {
            app(AccountMailOutbox::class)->ensureMailAvailable();
            $user = DB::transaction(function () use ($data): User {
                $user = $this->handleRegistration($data);
                app(AccountSecurity::class)->issue($user, AccountChallenge::VERIFY);

                return $user;
            });
        } catch (\Throwable $e) {
            $failure = $this->accountFailure($e);
            Log::error('Nie udało się przygotować aktywacji nowego konta.', ['event' => 'account.registration_mail_failed', ...$failure]);
            throw ValidationException::withMessages(['data.email' => __('We could not prepare the activation email. Please try again later.')]);
        }
        app(AccountSecurity::class)->rememberPending($user);
        session()->forget('url.intended');
        \Filament\Notifications\Notification::make()->title(__('Account created. Email confirmation is required.'))->body(__('The message is queued for sending.'))->info()->send();
        $this->redirect(route('filament.admin.auth.verify-email'));

        return null;
    }

    protected function getNameFormComponent(): Component
    {
        return TextInput::make('name')->label(__('Display name'))->rules(AccountRules::nameRules())->required()
            ->maxLength(config('account_security.name_max'))->dehydrateStateUsing(fn ($state) => trim($state))->autofocus();
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            $this->getNameFormComponent(),
            TextInput::make('full_name')->label(__('Full name'))->autocomplete('name')
                ->maxLength(config('account_security.name_max'))->rules(AccountRules::fullNameRules())
                ->dehydrateStateUsing(fn ($state): ?string => filled($state) ? trim($state) : null),
            TextInput::make('phone')->label(__('Phone number'))->type('tel')->autocomplete('tel')
                ->maxLength(config('account_security.phone_max'))->rules(AccountRules::phoneRules())
                ->dehydrateStateUsing(fn ($state): ?string => filled($state) ? trim($state) : null),
            $this->getEmailFormComponent(), $this->getPasswordFormComponent(), $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')->label(__('filament-panels::pages/auth/register.form.email.label'))->required()->email()
            ->maxLength(config('account_security.email_max'))->rules(AccountRules::unusedEmailRules());
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')->label(__('Password'))->password()->revealable()->required()
            ->rules(AccountRules::passwordRules())->same('passwordConfirmation')->validationMessages(['same' => __('The password confirmation does not match.')])
            ->helperText(__('Use :min to :max characters. A longer, unique password is recommended.', ['min' => config('account_security.password_min'), 'max' => config('account_security.password_max')]))
            ->dehydrateStateUsing(fn ($state): string => \Illuminate\Support\Facades\Hash::make($state));
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        return TextInput::make('passwordConfirmation')->label(__('filament-panels::pages/auth/register.form.password_confirmation.label'))->password()->revealable()
            ->required()->same('password')->validationMessages(['same' => __('The password confirmation does not match.')])->dehydrated(false);
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): Model
    {
        $user = $this->getUserModel()::create([
            ...Arr::only($data, ['name', 'full_name', 'phone', 'email', 'password']),
            'role' => Role::User,
        ]);
        $user->forceFill(['ui_theme' => \App\Services\Mail\MailAppearance::normalize(session('ui_theme')), 'ui_locale' => app()->getLocale()])->save();

        return $user;
    }
}
