<?php

return [
    'providers' => [
        'openai' => ['name' => 'OpenAI', 'url' => 'https://api.openai.com/v1'],
        'anthropic' => ['name' => 'Claude', 'url' => 'https://api.anthropic.com/v1'],
        'gemini' => ['name' => 'Gemini', 'url' => 'https://generativelanguage.googleapis.com/v1beta'],
    ],
    'connect_timeout_seconds' => 5,
    'timeout_seconds' => 25,
    'max_query_length' => 400,
    'max_output_tokens' => 200,
    'test_query' => 'Smartmi Humidifier 3 Lite',
    'oauth' => [
        'gemini' => [
            'client_id' => env('GEMINI_OAUTH_CLIENT_ID'),
            'client_secret' => env('GEMINI_OAUTH_CLIENT_SECRET'),
            'discovery_url' => 'https://accounts.google.com/.well-known/openid-configuration',
            'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'revoke_url' => 'https://oauth2.googleapis.com/revoke',
            'user_info_url' => 'https://openidconnect.googleapis.com/v1/userinfo',
            'api_scope' => 'https://www.googleapis.com/auth/cloud-platform',
        ],
        'claude' => [
            'client_id' => env('CLAUDE_OAUTH_CLIENT_ID'),
            'assertion_file' => env('CLAUDE_OAUTH_CLIENT_ASSERTION_FILE'),
            'operator_token_file' => env('CLAUDE_OAUTH_OPERATOR_TOKEN_FILE'),
            'issuer' => 'https://identity.anthropic.com/users',
            'authorize_url' => 'https://auth.claude.com/oauth/authorize',
            'par_url' => 'https://auth.claude.com/v1/oauth/par',
            'token_url' => 'https://auth.claude.com/v1/oauth/token',
            'revoke_url' => 'https://auth.claude.com/v1/oauth/revoke',
            'api_version' => '2023-06-01',
            'api_scope' => 'workspace:inference',
        ],
    ],
];
