<?php

declare(strict_types=1);

return [
    'enabled' => env('FASTSEARCH_ENABLED', true),

    'engine' => env('FASTSEARCH_ENGINE', 'socket'),

    'socket' => env('FASTSEARCH_SOCKET', storage_path('fastsearch/sockets/engine.sock')),

    'binary' => env('FASTSEARCH_BINARY', storage_path('fastsearch/engine/fastsearchd')),

    'index_path' => env('FASTSEARCH_INDEX_PATH', storage_path('fastsearch/indexes')),

    'memory_budget_mb' => (int) env('FASTSEARCH_MEMORY_BUDGET_MB', 128),

    'merge_fan_in' => (int) env('FASTSEARCH_MERGE_FAN_IN', 16),

    'max_temp_mb' => (int) env('FASTSEARCH_MAX_TEMP_MB', 0),

    'max_query_length' => (int) env('FASTSEARCH_MAX_QUERY_LENGTH', 256),

    'max_candidate_ids' => (int) env('FASTSEARCH_MAX_CANDIDATE_IDS', 5000),

    'index_batch_size' => (int) env('FASTSEARCH_INDEX_BATCH_SIZE', 1000),

    'query_timeout_ms' => (int) env('FASTSEARCH_QUERY_TIMEOUT_MS', 100),

    'max_index_lag_seconds' => (int) env('FASTSEARCH_MAX_INDEX_LAG_SECONDS', 5),

    /**
     * Registered Eloquent models using DevRavik\FastSearch\Concerns\FastSearchable.
     *
     * @var array<int, class-string>
     */
    'models' => [],

    'sync' => [
        'driver' => env('FASTSEARCH_SYNC_DRIVER', 'manual'),
        'queue' => env('FASTSEARCH_SYNC_QUEUE', 'default'),
        'max_attempts' => 5,
    ],

    'fallback' => [
        'enabled' => true,
        'on_timeout' => true,
        'on_unavailable' => true,
        'on_stale_index' => true,
        'on_candidate_limit' => true,
        'on_active_transaction' => true,
    ],

    'profiling' => [
        'enabled' => env('FASTSEARCH_PROFILING_ENABLED', false),
        'slow_query_ms' => (int) env('FASTSEARCH_SLOW_QUERY_MS', 100),
    ],
];
