<?php

return [
    'enabled' => (bool) env('CHATGPT_PLAN_ENABLED', false),
    'bind_host' => env('APP_BIND_HOST'),
    'directory' => storage_path('framework/chatgpt-plan'),
    'issuer' => 'https://auth.openai.com',
    'authorize_url' => 'https://auth.openai.com/api/accounts/authorize',
    'token_url' => 'https://auth.openai.com/api/accounts/oauth/token',
    'revoke_url' => 'https://auth.openai.com/api/accounts/oauth/revoke',
    'jwks_url' => 'https://auth.openai.com/.well-known/jwks.json',
    'resource' => 'https://api.openai.com/v1',
    'usage_url' => 'https://chatgpt.com/settings/usage',
    'connect_timeout_seconds' => 5,
    'request_timeout_seconds' => 60,
    'authorization_timeout_seconds' => 600,
    'stream_limit_bytes' => 2_000_000,
    'review_limit' => 8,
    'search_limit' => 8,
];
