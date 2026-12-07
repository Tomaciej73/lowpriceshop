<?php

return [
    'max_exa_reads' => (int) env('SEARCH_MAX_EXA_READS', 3),
    'timeout_seconds' => (int) env('SEARCH_OFFER_TIMEOUT_SECONDS', 10),
    'verification_ttl_seconds' => (int) env('SEARCH_OFFER_VERIFICATION_TTL_SECONDS', 300),
    'max_linked_candidates' => (int) env('SEARCH_MAX_LINKED_CANDIDATES', 8),
    'max_leads' => (int) env('SEARCH_MAX_LEADS', 30),
    'saved_searches_per_product' => (int) env('SEARCH_SAVED_RUNS_PER_PRODUCT', 10),
    'followup_min_stores' => (int) env('SEARCH_FOLLOWUP_MIN_STORES', 2),
    'followup_max_queries' => (int) env('SEARCH_FOLLOWUP_MAX_QUERIES', 3),
    'followup_max_candidates' => (int) env('SEARCH_FOLLOWUP_MAX_CANDIDATES', 6),
];
