<?php

namespace App\Models;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * Eloquent model over Laravel's `notifications` table, used to present a
 * browsable notification history. Sent notifications (price alerts, back-in-stock
 * alerts, scrape errors) are written here by the database notification channel.
 *
 * @property string $type
 * @property array $data
 * @property ?Carbon $read_at
 * @property Carbon $created_at
 */
class Notification extends DatabaseNotification
{
    public function getDataAttribute(mixed $value): array
    {
        $data = is_array($value) ? $value : $this->fromJson($value ?? '[]');

        return \App\Services\Localization\UiNotification::present($data, $this->attributes['type'] ?? null);
    }
}
