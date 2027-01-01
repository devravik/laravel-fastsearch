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

    'timeouts' => [
        'connect_ms' => (int) env('FASTSEARCH_CONNECT_TIMEOUT_MS', 1000),
        'search_ms' => (int) env('FASTSEARCH_SEARCH_TIMEOUT_MS', (int) env('FASTSEARCH_QUERY_TIMEOUT_MS', 100)),
        'write_ms' => (int) env('FASTSEARCH_WRITE_TIMEOUT_MS', 30000),
        'maintenance_ms' => (int) env('FASTSEARCH_MAINTENANCE_TIMEOUT_MS', 1800000),
        'job_poll_ms' => (int) env('FASTSEARCH_JOB_POLL_MS', 10),
    ],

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
        'scout_durable_sync' => (bool) env('FASTSEARCH_SCOUT_DURABLE_SYNC', false),
    ],

    'search' => [
        'policy' => env('FASTSEARCH_POLICY', 'native'),
        'fallback_on_unavailable' => env('FASTSEARCH_FALLBACK_ON_UNAVAILABLE'),
        'fallback_on_stale_index' => env('FASTSEARCH_FALLBACK_ON_STALE_INDEX'),
        'fallback_on_candidate_limit' => env('FASTSEARCH_FALLBACK_ON_CANDIDATE_LIMIT'),
        'fallback_on_active_transaction' => env('FASTSEARCH_FALLBACK_ON_ACTIVE_TRANSACTION'),
    ],

    'direct_search' => [
        'require_tenant' => (bool) env('FASTSEARCH_DIRECT_REQUIRE_TENANT', false),
        'tenant_column' => env('FASTSEARCH_TENANT_COLUMN', 'tenant_id'),
    ],

    'fallback' => [
        'enabled' => (bool) env('FASTSEARCH_SQL_FALLBACK', false),
        'on_timeout' => false,
        'on_unavailable' => false,
        'on_stale_index' => false,
        'on_candidate_limit' => false,
        'on_active_transaction' => false,
    ],

    'profiling' => [
        'enabled' => env('FASTSEARCH_PROFILING_ENABLED', false),
        'slow_query_ms' => (int) env('FASTSEARCH_SLOW_QUERY_MS', 100),
    ],

    'pagination' => [
        'max_total_hits' => env('FASTSEARCH_MAX_TOTAL_HITS') !== null ? (int) env('FASTSEARCH_MAX_TOTAL_HITS') : null,
        'count_mode' => env('FASTSEARCH_COUNT_MODE', 'exact'),
    ],

    'compaction' => [
        'enabled' => (bool) env('FASTSEARCH_COMPACTION_ENABLED', true),
        'target_segments' => (int) env('FASTSEARCH_COMPACTION_TARGET_SEGMENTS', 4),
        'soft_segment_limit' => (int) env('FASTSEARCH_COMPACTION_SOFT_SEGMENT_LIMIT', 8),
        'hard_segment_limit' => (int) env('FASTSEARCH_COMPACTION_HARD_SEGMENT_LIMIT', 32),
        'tombstone_ratio' => (float) env('FASTSEARCH_COMPACTION_TOMBSTONE_RATIO', 0.20),
    ],
];
