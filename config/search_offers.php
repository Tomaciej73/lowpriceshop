<?php

return [
    'excluded_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('SEARCH_OFFER_EXCLUDED_HOSTS'))))),
    'excluded_paths' => json_decode((string) env('SEARCH_OFFER_EXCLUDED_PATHS', '[]'), true) ?: [],
    'timeout_seconds' => (int) env('SEARCH_OFFER_TIMEOUT_SECONDS', 10),
    'verification_ttl_seconds' => (int) env('SEARCH_OFFER_VERIFICATION_TTL_SECONDS', 300),
    'minimum_title_overlap' => (float) env('SEARCH_OFFER_MINIMUM_TITLE_OVERLAP', 0.6),
];
