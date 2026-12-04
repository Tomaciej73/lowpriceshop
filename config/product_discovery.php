<?php

return [
    'enabled' => (bool) env('AUTO_DISCOVERY_ENABLED', true),
    'minimum_interval_seconds' => (int) env('AUTO_DISCOVERY_MINIMUM_INTERVAL_SECONDS', 3600),
    'products_per_tick' => (int) env('AUTO_DISCOVERY_PRODUCTS_PER_TICK', 5),
    'max_candidates' => (int) env('AUTO_DISCOVERY_MAX_CANDIDATES', 30),
    'max_new_offers' => (int) env('AUTO_DISCOVERY_MAX_NEW_OFFERS', 5),
    'queue' => env('AUTO_DISCOVERY_QUEUE', 'discovery'),
    'timeout_seconds' => (int) env('AUTO_DISCOVERY_TIMEOUT_SECONDS', 600),
    'worker_memory_mb' => (int) env('AUTO_DISCOVERY_WORKER_MEMORY_MB', 192),
    'worker_max_jobs' => (int) env('AUTO_DISCOVERY_WORKER_MAX_JOBS', 50),
    'poll_seconds' => (int) env('AUTO_DISCOVERY_STATUS_POLL_SECONDS', 30),
];
