<?php

return [
    'enabled' => env('CHATGPT_PLAN_ENABLED'),
    'bind_host' => env('APP_BIND_HOST'),
    'loopback_url' => env('CHATGPT_PLAN_LOOPBACK_URL'),
    'hosted_client_id' => env('CHATGPT_HOSTED_OAUTH_CLIENT_ID'),
    'hosted_client_secret' => env('CHATGPT_HOSTED_OAUTH_CLIENT_SECRET'),
    'host_id_file' => storage_path('app/chatgpt-plan/host-id'),
    'transfer_key_file' => storage_path('app/chatgpt-plan/transfer-key.enc'),
    'transfer_max_kib' => 128,
    'issuer' => 'https://auth.openai.com',
    'discovery_url' => 'https://auth.openai.com/.well-known/openid-configuration',
    'authorize_url' => 'https://auth.openai.com/api/accounts/authorize',
    'token_url' => 'https://auth.openai.com/api/accounts/oauth/token',
    'revoke_url' => 'https://auth.openai.com/api/accounts/oauth/revoke',
    'jwks_url' => 'https://auth.openai.com/.well-known/jwks.json',
    'resource' => 'https://api.openai.com/v1',
    'client_registration_url' => 'https://developers.openai.com/siwc/request-client-id',
    'interest_url' => 'https://openai.com/form/sign-in-with-chatgpt-interest/',
    'usage_url' => 'https://chatgpt.com/settings/usage',
    'authorization_timeout_seconds' => 600,
    'stream_limit_bytes' => 1_000_000,
];
