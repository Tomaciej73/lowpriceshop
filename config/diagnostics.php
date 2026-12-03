<?php

return [
    'log_format' => env('LOG_FORMAT'),
    'colorize' => (bool) env('LOG_COLORIZE'),
    'show_context' => (bool) env('LOG_SHOW_CONTEXT'),
    'single_line' => (bool) env('LOG_SINGLE_LINE'),
    'time_format' => env('LOG_TIME_FORMAT'),
    'timestamp_color' => env('LOG_TIMESTAMP_COLOR'),
    'app_color' => env('LOG_APP_COLOR'),
    'level_colors' => env('LOG_LEVEL_COLORS'),
    'audit_requests' => (bool) env('LOG_HTTP_REQUESTS'),
    'queue_heartbeat_logs' => (bool) env('LOG_QUEUE_HEARTBEATS'),
    'schedule_output' => env('SCHEDULE_LOG_OUTPUT'),
    'file_retention_days' => (int) env('LOG_DAILY_DAYS'),
    'file_prune_schedule' => env('LOG_FILE_PRUNE_SCHEDULE'),
    'audit_models' => (bool) env('AUDIT_MODELS_ENABLED'),
    'mail_poll_seconds' => (int) env('MAIL_STATUS_POLL_SECONDS'),
    'heartbeat_seconds' => (int) env('QUEUE_HEARTBEAT_SECONDS'),
    'export_lines' => (int) env('DIAGNOSTICS_EXPORT_LINES'),
    'export_bytes' => (int) env('DIAGNOSTICS_EXPORT_MAX_BYTES'),
];
