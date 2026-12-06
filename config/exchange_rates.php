<?php

return [
    'refresh_schedule' => env('EXCHANGE_RATES_REFRESH_SCHEDULE', '0 * * * *'),
    'missing_rate_retry_seconds' => (int) env('EXCHANGE_RATES_MISSING_RATE_RETRY_SECONDS', 3600),
    'request_timeout_seconds' => (int) env('EXCHANGE_RATES_REQUEST_TIMEOUT_SECONDS', 20),
    'providers' => [
        'frankfurter_global' => env('EXCHANGE_RATES_FRANKFURTER_GLOBAL_URL', 'https://api.frankfurter.dev/v2/rates'),
        'nbp' => env('EXCHANGE_RATES_NBP_URL', 'https://api.nbp.pl/api/exchangerates/rates'),
    ],
    'new_account_currencies' => [
        'primary_currency' => 'EUR',
        'secondary_currency' => 'USD',
    ],
];
