<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\Icons;
use App\Filament\Resources\UserResource;
use App\Filament\Traits\HasPhoneFormBar;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountSecurity;
use App\Services\Accounts\AccountRateLimiter;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    use HasPhoneFormBar;

    protected static string $resource = UserResource::class;

    protected ?string $requestedEmail = null;

    protected bool $changedPassword = false;

    protected bool $signedOut = false;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $email = AccountRules::email($data['email'] ?? '');
        if ($email !== $this->getRecord()->email) {
            app(AccountRateLimiter::class)->consume('email-change', config('account_security.limits.otp'), userId: $this->getRecord()->id, field: 'data.email');
            $this->requestedEmail = $email;
            $data['email'] = $this->getRecord()->email;
        }
        $this->changedPassword = filled($data['password'] ?? null);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var User $user */
        $user = $this->getRecord();
        $security = app(AccountSecurity::class);
        if ($this->changedPassword) {
            $user->forceFill(['auth_version' => (int) $user->auth_version + 1, 'remember_token' => Str::random(60)])->save();
            $security->revokeAccess($user);
            $security->notice($user, 'password_changed', $user->email);
        }
        if ($this->requestedEmail) {
            $security->requestEmailChange($user, $this->requestedEmail);
            if ($user->id === auth()->id()) {
                $security->rememberPending($user);
            }
        }
        if ($this->changedPassword && $user->id === auth()->id()) {
            Auth::logout();
            session()->invalidate();
            session()->regenerateToken();
            $this->signedOut = true;
        }
    }

    protected function getRedirectUrl(): ?string
    {
        if ($this->signedOut) {
            return route('filament.admin.auth.login');
        }
        if ($this->requestedEmail && $this->getRecord()->id === auth()->id()) {
            return route('filament.admin.auth.verify-email');
        }

        return parent::getRedirectUrl();
    }

    protected function formHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()->icon(Icons::Delete->value),
        ];
    }
}
