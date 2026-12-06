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
];
