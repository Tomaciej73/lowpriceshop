<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'pushover' => [
        'token' => env('PUSHOVER_APP_TOKEN'),
    ],

    'scraper' => [
        'api_token' => env('SCRAPER_API_TOKEN'),
        'max_redirects' => (int) env('SCRAPER_MAX_REDIRECTS'),
    ],

    'discovery' => [
        'enabled' => env('DISCOVERY_ENABLED', false),
        'base_url' => env('DISCOVERY_BASE_URL'),
        'api_key' => env('DISCOVERY_API_KEY'),
        'max_results' => env('DISCOVERY_MAX_RESULTS'),
        'timeout' => env('DISCOVERY_TIMEOUT'),
        'search_timeout' => env('DISCOVERY_SEARCH_TIMEOUT'),
    ],

    'searxng' => [
        'enabled' => (bool) env('SEARXNG_ENABLED', false),
        'url' => env('SEARXNG_URL'),
        'timeout' => (int) env('SEARXNG_TIMEOUT', 15),
    ],

    'search_fallback' => [
        'order' => env('SEARCH_FALLBACK_ORDER', 'brave,tavily,exa,serper'),
        'retry_delay' => (int) env('SEARCH_FALLBACK_RETRY_DELAY', 60),
    ],

    'brave' => [
        'api_key' => env('BRAVE_SEARCH_API_KEY'),
        'base_url' => env('BRAVE_SEARCH_BASE_URL', 'https://api.search.brave.com'),
        'monthly_limit' => (int) env('BRAVE_SEARCH_MONTHLY_LIMIT', 0),
        'timeout' => (int) env('BRAVE_SEARCH_TIMEOUT', 10),
        'max_results' => (int) env('BRAVE_SEARCH_MAX_RESULTS', 8),
    ],

    'tavily' => [
        'api_key' => env('TAVILY_API_KEY'),
        'base_url' => env('TAVILY_BASE_URL', 'https://api.tavily.com'),
        'timeout' => (int) env('TAVILY_TIMEOUT', 10),
        'max_results' => (int) env('TAVILY_MAX_RESULTS', 8),
    ],

    'serper' => [
        'api_key' => env('SERPER_API_KEY'),
        'starter_limit' => (int) env('SERPER_STARTER_LIMIT', 0),
        'shopping_url' => env('SERPER_SHOPPING_URL', 'https://google.serper.dev/shopping'),
        'timeout' => (int) env('SERPER_TIMEOUT', 10),
        'max_results' => (int) env('SERPER_MAX_RESULTS', 8),
    ],

    'exa' => [
        'api_key' => env('EXA_API_KEY'),
        'base_url' => env('EXA_SEARCH_BASE_URL', 'https://api.exa.ai'),
        'monthly_limit' => (int) env('EXA_SEARCH_MONTHLY_LIMIT', 0),
        'timeout' => (int) env('EXA_SEARCH_TIMEOUT', 10),
        'max_results' => (int) env('EXA_SEARCH_MAX_RESULTS', 8),
    ],

];
