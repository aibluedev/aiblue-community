<?php

return [
    // Trusted operator policy, validated against the worker's explicit safety envelope.
    'sources_per_project' => (int) env('WEBSITE_SOURCES_PER_PROJECT', 10),
    'max_pages' => (int) env('WEBSITE_MAX_PAGES', 8),
    'max_depth' => (int) env('WEBSITE_MAX_DEPTH', 2),
    'worker_seconds' => 110,
];
