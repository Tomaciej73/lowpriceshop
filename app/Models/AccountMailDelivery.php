<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountMailDelivery extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'available_at' => 'datetime', 'locked_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function challenge(): BelongsTo
    {
        return $this->belongsTo(AccountChallenge::class, 'account_challenge_id');
    }
}
