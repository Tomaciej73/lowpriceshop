<?php

return [
    'timeout_seconds' => (int) env('SEARCH_OFFER_TIMEOUT_SECONDS', 10),
    'verification_ttl_seconds' => (int) env('SEARCH_OFFER_VERIFICATION_TTL_SECONDS', 300),
    'max_linked_candidates' => (int) env('SEARCH_MAX_LINKED_CANDIDATES', 8),
    'max_leads' => (int) env('SEARCH_MAX_LEADS', 30),
];
