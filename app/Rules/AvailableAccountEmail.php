<?php

namespace App\Rules;

use App\Models\User;
use App\Services\Accounts\AccountRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AvailableAccountEmail implements ValidationRule
{
    public function __construct(private ?User $ignore = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (AccountRules::emailIsTaken(AccountRules::email($value), $this->ignore)) {
            $fail(__('This email address is no longer available. Choose another address.'));
        }
    }
}
