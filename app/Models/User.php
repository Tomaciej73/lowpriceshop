<?php

namespace App\Models;

use App\Enums\NotificationMethods;
use App\Enums\Role;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Filament\Panel\Concerns\HasNotifications;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Accounts\AccountRules;
use App\Services\Accounts\AccountSecurity;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property string $name
 * @property string|null $full_name
 * @property string|null $phone
 * @property string $email
 * @property array $settings
 * @property ?string $primary_currency
 * @property ?string $secondary_currency
 * @property ?string $personal_ai_method
 * @property Role $role
 */
class User extends Authenticatable implements FilamentUser, MustVerifyEmail, HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasNotifications, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'full_name',
        'phone',
        'email',
        'password',
        'settings',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'auth_version',
        'pending_email',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'settings' => 'array',
            'search_preferences' => 'array',
            'role' => Role::class,
            'auth_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            if ($user->primary_currency === null && $user->secondary_currency === null) {
                $user->forceFill(config('exchange_rates.new_account_currencies'));
            }
        });
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn ($value): string => AccountRules::email($value));
    }

    public function preferredLocale(): string
    {
        return \App\Services\Localization\UiLocale::valid($this->ui_locale) ? $this->ui_locale : config('app.locale');
    }

    public function notifications(): MorphMany
    {
        return $this->morphMany(Notification::class, 'notifiable')->latest();
    }

    public function sendEmailVerificationNotification(): void
    {
        app(AccountSecurity::class)->issue($this, AccountChallenge::VERIFY);
    }

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Get notification setting(s) for a specific method.
     */
    public function getNotificationSettings(NotificationMethods $method, string $settingPath = '', mixed $default = null): mixed
    {
        return data_get(
            $this->settings,
            'notifications.'.$method->value.($settingPath ? '.'.$settingPath : ''),
            $default
        );
    }

    /**
     * Set Pushover user key.
     *
     * @see https://github.com/laravel-notification-channels/pushover?tab=readme-ov-file#advanced-usage-and-configuration
     *
     * Other notification channels may implement user settings differently.
     */
    public function routeNotificationForPushover()
    {
        return $this->getNotificationSettings(NotificationMethods::Pushover, 'user_key');
    }

    /**
     * Determine whether the user has the Admin role.
     */
    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /** @return HasMany<UserAiConnection, $this> */
    public function aiConnections(): HasMany
    {
        return $this->hasMany(UserAiConnection::class);
    }

    /**
     * All users can access panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}
