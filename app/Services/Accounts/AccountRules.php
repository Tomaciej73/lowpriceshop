<?php

namespace App\Services\Accounts;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountRules
{
    public static function email(mixed $value): string
    {
        return is_string($value) ? Str::lower(trim($value)) : '';
    }

    public static function emailRules(): array
    {
        return ['required', 'string', 'email:rfc', 'max:'.config('account_security.email_max')];
    }

    public static function passwordRules(): array
    {
        return ['required', 'string', 'min:'.config('account_security.password_min'), 'max:'.config('account_security.password_max')];
    }

    public static function unusedEmailRules(?User $ignore = null): array
    {
        return [...self::emailRules(), Rule::unique('users', 'email')->ignore($ignore?->id), Rule::unique('users', 'pending_email')->ignore($ignore?->id),
            new \App\Rules\AvailableAccountEmail($ignore),
        ];
    }

    public static function emailIsTaken(string $email, ?User $ignore = null): bool
    {
        return User::query()->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->where(fn ($query) => $query->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                ->orWhereRaw('LOWER(TRIM(pending_email)) = ?', [$email]))->exists();
    }

    public static function nameRules(): array
    {
        return ['required', 'string', 'max:'.config('account_security.name_max'), 'regex:/\A[^\p{Cc}\p{Cf}]*\z/u'];
    }

    public static function fullNameRules(): array
    {
        return ['nullable', 'string', 'max:'.config('account_security.name_max'), 'regex:/\A[^\p{Cc}\p{Cf}]*\z/u'];
    }

    public static function phoneRules(): array
    {
        return ['nullable', 'string', 'max:'.config('account_security.phone_max'), 'regex:/\A\+?[0-9][0-9 ()\-.]*[0-9]\z/D'];
    }

    public static function codeRules(): array
    {
        return ['required', 'string', 'regex:/^[0-9]{'.config('account_security.code_length').'}$/D'];
    }

    public static function tokenIsValid(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/iD', $token) === 1;
    }
}
