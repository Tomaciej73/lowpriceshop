<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountChallenge extends Model
{
    public const VERIFY = 'verify_email';
    public const RESET = 'reset_password';

    protected $guarded = ['id'];

    protected $hidden = ['code_hash', 'token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'sent_at' => 'datetime', 'consumed_at' => 'datetime', 'attempts' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->consumed_at === null && $this->expires_at->isFuture()
            && $this->attempts < config('account_security.max_attempts');
    }
}
