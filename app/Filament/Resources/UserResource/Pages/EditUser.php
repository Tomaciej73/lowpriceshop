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
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

class EditUser extends EditRecord
{
    use HasPhoneFormBar;
    use \App\Filament\Traits\AccountFeedback;

    protected static string $resource = UserResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected ?string $requestedEmail = null;

    protected bool $changedPassword = false;

    protected bool $signedOut = false;

    protected bool $confirmingOwnEmail = false;

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        $this->data['email'] = AccountRules::email($this->data['email'] ?? '');
        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->requestedEmail = null;
        $this->confirmingOwnEmail = false;
        $this->signedOut = false;
        $email = AccountRules::email($data['email'] ?? '');
        if ($email !== AccountRules::email($this->getRecord()->email)) {
            if ($email !== $this->getRecord()->pending_email) {
                app(AccountRateLimiter::class)->consume('email-change', config('account_security.limits.otp'), userId: $this->getRecord()->id, field: 'data.email');
            }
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
        $editingOwnAccount = $user->id === auth()->id();
        $security = app(AccountSecurity::class);
        if ($this->changedPassword) {
            $user->forceFill(['auth_version' => (int) $user->auth_version + 1, 'remember_token' => Str::random(60)])->save();
            $security->revokeAccess($user);
            $security->notice($user, 'password_changed', $user->email);
        }
        if ($this->requestedEmail) {
            try {
                $security->requestEmailChange($user, $this->requestedEmail);
                $user->refresh();
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['data.email' => collect($e->errors())->flatten()->first()]);
            } catch (\Throwable $e) {
                $this->accountFeedbackLevel = 'danger';
                Log::error('Nie udało się przygotować potwierdzenia zmiany adresu e-mail.', ['event' => 'account.email_change_failed', 'user_id' => $user->id, ...\App\Services\Mail\MailDeliveryFailure::describe($e)]);
                throw ValidationException::withMessages(['data.email' => __('We could not prepare the confirmation email. Your email address has not changed. Please try again later.')]);
            }
            $this->confirmingOwnEmail = $editingOwnAccount;
        }
        if ($this->changedPassword && $editingOwnAccount) {
            Auth::logout();
            session()->invalidate();
            session()->regenerateToken();
            $this->signedOut = true;
        }
        if ($this->confirmingOwnEmail) {
            // A password change invalidates the signed-in session. Keep only the
            // confirmation context in the new session, after invalidation.
            $security->rememberPending($user);
        }
    }

    public function resumeEmailConfirmation(): void
    {
        $user = $this->getRecord()->fresh();
        abort_unless($user->id === auth()->id() && filled($user->pending_email), 403);
        app(AccountSecurity::class)->rememberPending($user);
        $this->redirect(route('filament.admin.auth.verify-email'));
    }

    protected function getSavedNotification(): ?Notification
    {
        if ($this->requestedEmail) {
            return Notification::make()->title(__('Confirm your new email address'))
                ->body(__('Your current address remains active until you confirm the new address.'))->info()->duration(5000);
        }

        return parent::getSavedNotification();
    }

    protected function getRedirectUrl(): ?string
    {
        if ($this->confirmingOwnEmail) {
            return route('filament.admin.auth.verify-email');
        }
        if ($this->signedOut) {
            return route('filament.admin.auth.login');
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
