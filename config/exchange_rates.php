<?php

return [
    'refresh_schedule' => env('EXCHANGE_RATES_REFRESH_SCHEDULE', '0 * * * *'),
    'new_account_currencies' => [
        'primary_currency' => 'EUR',
        'secondary_currency' => 'USD',
    ],
];
