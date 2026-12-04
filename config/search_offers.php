<?php

return [
    'timeout_seconds' => (int) env('SEARCH_OFFER_TIMEOUT_SECONDS', 10),
    'verification_ttl_seconds' => (int) env('SEARCH_OFFER_VERIFICATION_TTL_SECONDS', 300),
];
