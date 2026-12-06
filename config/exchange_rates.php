<?php

return [
    'refresh_schedule' => env('EXCHANGE_RATES_REFRESH_SCHEDULE', '0 * * * *'),
    'missing_rate_retry_seconds' => (int) env('EXCHANGE_RATES_MISSING_RATE_RETRY_SECONDS', 3600),
    'new_account_currencies' => [
        'primary_currency' => 'EUR',
        'secondary_currency' => 'USD',
    ],
];
