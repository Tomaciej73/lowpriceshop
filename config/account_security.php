<?php

return [
    'code_length' => (int) env('EMAIL_VERIFICATION_CODE_LENGTH'),
    'verification_minutes' => (int) env('EMAIL_VERIFICATION_CODE_TTL_MINUTES'),
    'max_attempts' => (int) env('EMAIL_VERIFICATION_MAX_ATTEMPTS'),
    'resend_seconds' => (int) env('EMAIL_VERIFICATION_RESEND_COOLDOWN_SECONDS'),
    'email_max' => (int) env('EMAIL_MAX_LENGTH'),
    'name_max' => (int) env('FULL_NAME_MAX_LENGTH'),
    'phone_max' => (int) env('PHONE_MAX_LENGTH', env('FULL_NAME_MAX_LENGTH')),
    'password_min' => (int) env('PASSWORD_MIN_LENGTH'),
    'password_max' => (int) env('PASSWORD_MAX_LENGTH'),
    'reset_minutes' => (int) env('PASSWORD_RESET_TOKEN_TTL_MINUTES'),
    'response_ms' => (int) env('PASSWORD_RESET_MIN_RESPONSE_MS'),
    'jitter_ms' => (int) env('PASSWORD_RESET_RESPONSE_JITTER_MS'),
    'limits' => [
        'auth' => (int) env('RATE_LIMIT_AUTH_REQUESTS'),
        'login' => (int) env('RATE_LIMIT_LOGIN_FAILURES'),
        'otp' => (int) env('RATE_LIMIT_OTP_REQUESTS'),
        'reset' => (int) env('RATE_LIMIT_PASSWORD_RESET_REQUESTS'),
        'window' => (int) env('RATE_LIMIT_AUTH_WINDOW_SECONDS'),
        'block' => (int) env('RATE_LIMIT_BLOCK_SECONDS'),
    ],
    'outbox' => [
        'batch' => (int) env('AUTH_MAIL_OUTBOX_BATCH_SIZE'),
        'attempts' => (int) env('AUTH_MAIL_OUTBOX_MAX_ATTEMPTS'),
        'retry_seconds' => (int) env('AUTH_MAIL_OUTBOX_RETRY_BASE_SECONDS'),
        'retry_max_seconds' => (int) env('AUTH_MAIL_OUTBOX_RETRY_MAX_SECONDS'),
        'lock_seconds' => (int) env('AUTH_MAIL_OUTBOX_LOCK_TIMEOUT_SECONDS'),
        'retention_days' => (int) env('AUTH_MAIL_OUTBOX_RETENTION_DAYS'),
    ],
];
