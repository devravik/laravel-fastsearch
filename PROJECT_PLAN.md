# Laravel FastSearch - Detailed Project Plan

Package: `devravik/laravel-fastsearch` Repository: [github.com/devravik/laravel-fastsearch](https://github.com/devravik/laravel-fastsearch?utm_source=chatgpt.com) Native engine: Blood PHP integration: Laravel / Eloquent Proposed license: MIT Distribution: Packagist + GitHub Releases

> High-performance native search acceleration for existing Laravel applications, without requiring an external search service or replacing your database.

The repository has not been modified. This is the proposed project specification.

# 1. Project vision

Laravel FastSearch should become a lightweight alternative for developers who need faster search functionality but do not want to adopt Algolia, Meilisearch, Typesense or Elasticsearch.

Instead of building another standalone search platform, we will build a database search acceleration layer tightly integrated with Eloquent, using a native engine written in Blood.

## Primary objectives

- Minimal changes to existing Laravel applications.
- No additional physical or virtual server.
- No third-party search subscription.
- No database migration.
- Low memory and CPU consumption.
- Native integration with Eloquent.
- Automatic search index maintenance.
- Significant, reproducible performance improvements.
- Preserve existing database permissions, filters and relationships.

## Product positioning

| Solution           | Primary purpose                                               |
| ------------------ | ------------------------------------------------------------- |
| Algolia            | Managed search platform                                       |
| Meilisearch        | General-purpose search engine                                 |
| Elasticsearch      | Distributed search and analytics                              |
| Typesense          | Search engine with typo tolerance                             |
| Laravel Scout      | Search integration abstraction                                |
| Laravel FastSearch | Native search acceleration for existing Eloquent applications |

Our primary audience will be Laravel developers hosting applications on ordinary VPS instances, including inexpensive servers with limited RAM.

# 2. Target problems

## 2.1 Slow wildcard searches

```
Product::where('name', 'LIKE', "%{$search}%")->get();
```

For large tables, ordinary B-tree indexes generally cannot efficiently resolve arbitrary leading-wildcard searches.

## 2.2 Searching multiple columns

```
Customer::where(function ($query) use ($search) {
    $query->where('name', 'LIKE', "%{$search}%")
        ->orWhere('email', 'LIKE', "%{$search}%")
        ->orWhere('phone', 'LIKE', "%{$search}%");
})->paginate(20);
```

The cost of this query can increase significantly as the table grows.

## 2.3 Slow search combined with filters

```
Product::where('category_id', 10)
    ->where('status', 'active')
    ->where('name', 'LIKE', '%iphone%')
    ->orderBy('created_at', 'desc')
    ->paginate(20);
```

## 2.4 External search infrastructure

Developers often introduce:

- Separate search services.
- Additional server resources.
- Search-specific data synchronization.
- Queue workers.
- API credentials.
- Additional monitoring.
- Monthly infrastructure costs.

FastSearch should minimize these requirements.

# 3. Developer experience

## 3.1 Package installation

```
composer require devravik/laravel-fastsearch
```

```
php artisan fastsearch:install
```

The installation command should:

1. Detect operating system and CPU architecture.
2. Install or locate a compatible native engine.
3. Verify the binary checksum.
4. Publish Laravel configuration.
5. Prepare index storage.
6. Check required permissions.
7. Run an engine health check.
8. Explain how to register searchable models.

The Blood compiler should not be required on the production server.

## 3.2 Model configuration

```
use DevRavik\FastSearch\Concerns\FastSearchable;

class Product extends Model
{
    use FastSearchable;

    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => [
                'name',
                'description',
                'sku',
            ],

            'filterable' => [
                'category_id',
                'status',
                'price',
            ],

            'sortable' => [
                'price',
                'created_at',
            ],
        ];
    }
}
```

## 3.3 Index creation

```
php artisan fastsearch:index Product
```

Or index every registered model:

```
php artisan fastsearch:index --all
```

## 3.4 Basic usage

```
Product::fastSearch('iphone')->get();
```

## 3.5 Eloquent filters

```
Product::fastSearch('iphone')
    ->where('status', 'active')
    ->where('category_id', 10)
    ->whereBetween('price', [10000, 100000])
    ->orderBy('price')
    ->paginate(20);
```

## 3.6 Relationship support

```
Product::fastSearch('iphone')
    ->with(['category', 'brand'])
    ->whereHas('category', function ($query) {
        $query->where('status', 'active');
    })
    ->paginate(20);
```

## 3.7 Specific column searches

```
Customer::fastSearch('ravi', [
    'name',
    'email',
])->get();
```

## 3.8 Query scopes

```
Product::active()
    ->fastSearch('samsung')
    ->latest()
    ->paginate(20);
```

For the MVP, `fastSearch()` should behave as an Eloquent query scope. More advanced execution planning can be introduced later.

All APIs shown here are proposed APIs to be implemented.

# 4. System architecture

## Existing Laravel application

Controllers · Services · Eloquent models

devravik/laravel-fastsearch

Laravel integration package

Eloquent query scope

Model configuration

Index synchronization

Query planner

## FastSearch Native Engine

Implemented in Blood

Tokenizer

Inverted index

Trigram index

Query executor

Bitmap filters

Ranking engine

Storage

Compaction

Concurrency

Existing SQL database

Authoritative records

Local index files

Persistent search structures

# 5. Native engine architecture

The native engine should remain independent of Laravel and PHP. This will allow us to support other languages and frameworks later.

## 5.1 Tokenizer

Responsible for transforming searchable text into indexed terms.

Features:

- Case normalization.
- Unicode-aware tokenization.
- Configurable punctuation handling.
- Field-specific tokenization.
- Optional accent normalization.
- Stop words.
- Numeric token support.
- Email, phone number and SKU handling.

For example:

```
Input:
Apple iPhone 16 Pro Max

Tokens:
apple
iphone
16
pro
max
```

Different fields should have different tokenizers.

| Field type    | Tokenizer           |
| ------------- | ------------------- |
| Product name  | Word tokenizer      |
| Description   | Full-text tokenizer |
| Email         | Exact and substring |
| Phone         | Normalized numeric  |
| SKU           | Exact and prefix    |
| Customer name | Word and substring  |

## 5.2 Inverted index

Maps indexed terms to matching documents.

```
apple   → [1, 15, 28, 40]
iphone  → [1, 15, 91, 120]
samsung → [2, 16, 29]
```

Instead of scanning every record, the engine retrieves and intersects posting lists.

### Optimization opportunities

- Sorted posting lists.
- Delta encoding.
- Variable-length integer encoding.
- Skip blocks.
- Efficient intersections.
- SIMD acceleration where supported and benchmarked.

## 5.3 Trigram index

This will be especially important because our main competitor is the existing SQL `LIKE '%query%'` pattern.

For the string:

```
iphone
```

We generate:

```
iph
pho
hon
one
```

Each trigram maps to a set of document IDs.

Searching for `phon` retrieves documents containing the required trigrams, followed by a verification step.

This reduces the number of records that must be checked.

Important considerations:

- Trigram matches are candidates, not necessarily final substring matches.
- Queries shorter than three characters require another strategy or SQL fallback.
- Unicode and SQL collation differences must not cause valid matches to be omitted.
- Index size must be monitored because trigram indexes can become large.

## 5.4 Prefix index

Used for autocomplete and search-as-you-type.

```
i
ip
iph
ipho
iphon
iphone
```

Potential implementation:

- Sorted term dictionaries for MVP.
- Binary prefix-range lookup.
- Finite-state transducers for later optimization.

## 5.5 Bitmap filtering

Used for accelerating conditions such as:

```
->where('category_id', 10)
->where('status', 'active')
```

Illustrative bitmap filtering across eight records

Search: iPhone

1

1

0

1

0

0

1

0

Category = 10

1

0

1

1

1

0

0

1

Status = active

0

1

1

1

0

1

1

1

Combined AND result

0

0

0

1

0

0

0

0

Only record 4 satisfies all three conditions.

Implementation options:

- Dense bitsets for compact document ranges.
- Sorted arrays for sparse values.
- Roaring-style compressed bitmaps as a later optimization.

## 5.6 Ranking engine

Initially support exact and substring match semantics.

Later introduce:

- BM25.
- Field weights.
- Exact-match boosting.
- Prefix boosting.
- Typo penalties.
- Phrase matching.
- Configurable relevance ranking.

For example:

```
protected $fastSearchWeights = [
    'name'        => 10,
    'sku'         => 8,
    'description' => 2,
];
```

## 5.7 Search execution

The native engine should support:

- Exact search.
- Prefix search.
- Contains search.
- Token intersection.
- Token union.
- Filtering.
- Candidate counting.
- Pagination.
- Relevance ranking in later releases.

# 6. Storage architecture

We should not keep the complete index loaded into application memory.

Instead, we should develop a disk-backed search engine using memory-mapped index files.

```
storage/fastsearch/
├── engine/
│   ├── fastsearchd
│   └── libfastsearch.so
├── indexes/
│   ├── products/
│   │   ├── manifest.json
│   │   ├── segments/
│   │   │   ├── segment-00001/
│   │   │   │   ├── terms.bin
│   │   │   │   ├── postings.bin
│   │   │   │   ├── trigrams.bin
│   │   │   │   ├── documents.bin
│   │   │   │   └── filters.bin
│   │   │   └── segment-00002/
│   │   └── metadata.bin
│   └── customers/
├── locks/
├── logs/
└── sockets/
```

## Storage design

| Component             | Implementation                  |
| --------------------- | ------------------------------- |
| Term dictionary       | Sorted binary representation    |
| Posting lists         | Compressed document IDs         |
| Original primary keys | Compact document mapping        |
| Trigrams              | Compressed candidate lists      |
| Filter values         | Bitmaps / sorted numeric arrays |
| Manifest              | Versioned metadata              |
| Index updates         | Immutable incremental segments  |
| Read access           | Memory-mapped files             |
| Recovery              | Atomic manifest publication     |
| Compaction            | Background segment merging      |

## Why immutable segments?

Whenever database records change, we should not rebuild the entire index.

Instead:

1. Write new or updated documents into a small segment.
2. Record deleted or superseded document IDs.
3. Atomically publish the new index generation.
4. Merge smaller segments when necessary.
5. Remove old segments only after readers release them.

This provides efficient updates and allows multiple PHP workers to query consistent index snapshots.

Memory mapping also allows the operating system to share file-backed pages across processes. However, memory mapping does not mean the index consumes no physical RAM.

# 7. PHP-to-Blood communication

We should support two deployment modes.

Phase 1

### Local daemon

PHP-FPM

Unix socket

FastSearch Engine

Index files

Shared resources and isolated native failures.

Phase 2

### Embedded mode

PHP-FPM

Native function

libfastsearch.so

Index files

No persistent daemon or socket overhead.

### Why start with local daemon mode?

- Simpler concurrency management.
- One shared engine across PHP-FPM workers.
- Easier recovery if the native engine crashes.
- No PHP FFI configuration required.
- Can be controlled by systemd or Supervisor.
- Uses the existing application machine.

Blood supports native library exports, so embedded mode is technically feasible. PHP FFI also supports native libraries, but its use can be restricted by server configuration.&#x20;

[image](https://www.google.com/s2/favicons?domain=https://github.com\&sz=32)

GitHub

+1



Considering Blood's pre-alpha status, process isolation is the safer starting point.

# 8. Eloquent query integration

This will be the most important part of the Laravel package.

We should not build our own replacement for the Eloquent ORM.

## Phase 1: Candidate ID acceleration

Consider:

```
Product::fastSearch('iphone')
    ->where('status', 'active')
    ->paginate(20);
```

Execution:

1. BloodSearch reads the search index.
2. It returns a complete, bounded set of candidate primary keys.
3. Laravel adds a primary-key constraint to the existing Eloquent query.
4. SQL verifies the search conditions where appropriate.
5. SQL applies remaining filters, permissions, ordering and pagination.
6. Laravel hydrates normal Eloquent models.

Illustrative SQL:

```
SELECT *
FROM products
WHERE id IN (101, 205, 309, 711)
AND status = 'active'
AND name LIKE '%iphone%'
LIMIT 20;
```

The remaining wildcard verification must only run against candidate records.

## Phase 2: Native filter acceleration

When developers configure filterable columns:

```
Product::fastSearch('iphone')
    ->where('category_id', 10)
    ->where('status', 'active')
    ->get();
```

Our engine could process eligible filters internally before passing results to SQL.

SQL should still enforce final authorization and correctness.

## Phase 3: Cost-based query planner

The query planner would decide between:

| Situation                               | Execution strategy              |
| --------------------------------------- | ------------------------------- |
| Small table                             | SQL                             |
| Highly selective indexed SQL filter     | SQL                             |
| Expensive substring search              | FastSearch                      |
| Large text search with indexed filters  | Native engine + SQL             |
| Excessively broad candidate set         | SQL or temporary-table strategy |
| Unsupported SQL condition               | SQL-assisted execution          |
| Index unavailable                       | SQL fallback                    |
| Index stale beyond configured threshold | SQL fallback                    |
| Open transaction requiring latest data  | SQL fallback                    |

### Important performance principle

FastSearch should not try to accelerate queries that MySQL or PostgreSQL already handles efficiently.

For example:

```
Product::where('id', 123)->first();
```

There is no reason to involve FastSearch in this query.

# 9. Automatic index synchronization

## 9.1 Initial indexing

The package should retrieve only configured columns.

```
Product::query()
    ->select([
        'id',
        'name',
        'description',
        'sku',
    ])
    ->chunkById(1000, function ($products) {
        // Send records to native index writer.
    });
```

This avoids loading the entire database table into PHP memory.

## 9.2 Transactional change tracking

We need to account for:

- Model saves.
- Deletes.
- Soft deletes.
- Bulk updates.
- Bulk imports.
- Raw SQL updates.
- Changes from other applications.

Laravel model observers alone are insufficient because some bulk operations do not dispatch individual model events.

The proposed solution is a durable change-tracking table.

```
fastsearch_changes

id
index_name
record_id
operation
created_at
attempts
```

1. Database record is inserted, updated or deleted.
2. Change notification is recorded in the same transaction.
3. After commit, the change worker reads affected IDs.
4. The worker retrieves the latest authoritative database records.
5. Blood applies idempotent index updates and publishes a new generation.
6. Successfully processed change notifications are acknowledged.

## 9.3 Synchronization modes

| Mode                 | Description                                    | Release |
| -------------------- | ---------------------------------------------- | ------- |
| Manual               | Developer explicitly refreshes indexes         | MVP     |
| Model events         | Common Laravel model operations                | MVP     |
| Database triggers    | Captures supported direct SQL and bulk changes | Beta    |
| Transactional outbox | Durable incremental change processing          | Beta    |
| MySQL binlog         | Native change-data capture                     | Future  |
| PostgreSQL CDC       | Logical replication-based capture              | Future  |

## 9.4 Consistency requirements

The index is eventually consistent by default.

SQL verification can remove outdated hits, but it cannot independently recover newly matching records missing from a stale index.

Therefore, we must:

- Track indexing lag.
- Fall back to SQL when configured freshness limits are exceeded.
- Support manual index invalidation after bulk operations.
- Bypass acceleration for operations requiring strict transactional consistency.
- Never advertise exact real-time consistency until it has been proven.
- Document unsupported operations such as schema changes and trigger-bypassing operations.

This is essential for real production adoption.

# 10. Laravel configuration

Proposed `config/fastsearch.php`:

```
return [

    'enabled' => env('FASTSEARCH_ENABLED', true),

    'engine' => env('FASTSEARCH_ENGINE', 'socket'),

    'socket' => storage_path('fastsearch/sockets/engine.sock'),

    'binary' => storage_path('fastsearch/engine/fastsearchd'),

    'index_path' => storage_path('fastsearch/indexes'),

    'memory_budget_mb' => 64,

    'max_query_length' => 256,

    'max_candidate_ids' => 5000,

    'index_batch_size' => 1000,

    'query_timeout_ms' => 100,

    'max_index_lag_seconds' => 5,

    'sync' => [
        'driver' => 'outbox',
        'queue' => 'default',
    ],

    'fallback' => [
        'enabled' => true,
        'on_timeout' => true,
        'on_unavailable' => true,
        'on_stale_index' => true,
    ],

    'profiling' => [
        'enabled' => false,
        'slow_query_ms' => 100,
    ],

];
```

All defaults should be measured and adjusted during development, especially candidate limits and timeout values.

# 11. Artisan commands

| Command                      | Purpose                              |
| ---------------------------- | ------------------------------------ |
| `fastsearch:install`         | Install and configure native engine  |
| `fastsearch:index Product`   | Build an index for a model           |
| `fastsearch:index --all`     | Build all indexes                    |
| `fastsearch:reindex Product` | Rebuild and atomically replace index |
| `fastsearch:drop Product`    | Safely delete an index               |
| `fastsearch:status`          | Display current health               |
| `fastsearch:stats`           | Display index and query statistics   |
| `fastsearch:sync`            | Process pending changes              |
| `fastsearch:compact`         | Merge index segments                 |
| `fastsearch:verify`          | Verify index integrity               |
| `fastsearch:analyze`         | Identify expensive search queries    |
| `fastsearch:benchmark`       | Run standardized benchmarks          |
| `fastsearch:doctor`          | Diagnose installation problems       |
| `fastsearch:start`           | Start the local engine               |
| `fastsearch:stop`            | Stop the local engine                |

Example status output:

```
Laravel FastSearch

Engine status:       Running
Engine version:      0.1.0
Mode:                Unix socket
Registered models:   3

Indexes
---------------------------------------------------
products     1,250,000 records   READY
customers      450,000 records   READY
orders       2,400,000 records   SYNCING

Pending changes:    120
Indexing lag:       0.8 seconds
```

# 12. Security and reliability

Security must be part of the initial implementation.

## Mandatory requirements

- Preserve Eloquent global scopes.
- Preserve soft-delete constraints.
- Preserve tenant boundaries.
- Never hydrate unauthorized records.
- Never expose unauthorized search metadata or counts.
- Use bound SQL parameters.
- Limit incoming query sizes.
- Limit maximum candidate sets.
- Support query timeouts.
- Protect index access using filesystem permissions.
- Protect Unix socket access.
- Verify binary checksums during installation.
- Avoid storing sensitive, non-searchable columns.
- Disable public TCP listeners by default.
- Handle malformed index files safely.
- Support rebuilding indexes after corruption.
- Automatically fall back when the engine is unavailable.
- Avoid logging customer search terms or indexed content by default.

Blood itself is currently pre-alpha, and its maintainers acknowledge gaps in the ownership checker.&#x20;

[image](https://www.google.com/s2/favicons?domain=https://github.com\&sz=32)

GitHub



For this reason, native engine isolation, fuzz testing and crash recovery should be release requirements, not optional improvements.

# 13. Competitive performance strategy

To beat existing solutions, we must optimize the entire search path rather than simply use a faster programming language.

| Optimization             | Intended benefit                         |
| ------------------------ | ---------------------------------------- |
| Native execution         | Reduced PHP processing overhead          |
| Unix sockets             | Low local communication overhead         |
| Embedded library         | Remove interprocess calls                |
| Compact document storage | Reduce duplication                       |
| Compressed posting lists | Reduce memory and disk bandwidth         |
| Memory mapping           | Avoid loading entire indexes             |
| SIMD intersections       | Process candidate sets faster            |
| Adaptive bitmaps         | Efficient combined filters               |
| Incremental indexing     | Reduce update overhead                   |
| Batched synchronization  | Reduce database and native-call overhead |
| Cost-based planner       | Avoid unnecessary acceleration           |
| Primary-key-only results | Reduce response serialization            |

# 14. Benchmark framework

This project should be benchmark-driven from day one.

## Competitors

- MySQL LIKE.
- MySQL FULLTEXT.
- PostgreSQL `pg_trgm`.
- SQLite FTS5.
- Laravel Scout database engine.
- Meilisearch.
- Typesense.
- Tantivy as an optional native-engine baseline.

PostgreSQL and SQLite already support accelerated substring-search strategies. They are important competitors, not merely databases we can assume will be slower.&#x20;

[image](https://www.google.com/s2/favicons?domain=https://www.postgresql.org\&sz=32)

www\.postgresql.org

+1



## Dataset sizes

- 10,000 records.
- 100,000 records.
- 1 million records.
- 5 million records.
- 10 million records.

## Test workloads

| ID        | Workload                    |
| --------- | --------------------------- |
| BENCH-001 | Exact text match            |
| BENCH-002 | Single-column substring     |
| BENCH-003 | Multi-column substring      |
| BENCH-004 | Prefix search               |
| BENCH-005 | Search with category filter |
| BENCH-006 | Search with numeric range   |
| BENCH-007 | Search with sorting         |
| BENCH-008 | Paginated search            |
| BENCH-009 | Concurrent search requests  |
| BENCH-010 | Search during indexing      |
| BENCH-011 | Incremental updates         |
| BENCH-012 | Initial bulk indexing       |
| BENCH-013 | Index rebuild               |
| BENCH-014 | Cold-start performance      |
| BENCH-015 | Low-memory server workload  |

## Proposed performance acceptance targets

### Target: One million product records

Native search p50

# Under 5 ms

Native search p95

# Under 15 ms

Idle engine RSS

# Under 20 MB

Working-memory budget

# 64 MB

Indexing target

# 10,000 docs/sec

Additional machines

# 0

These are engineering targets, not achieved benchmark results. Each must be qualified by document size, query type, hardware and concurrency.

We must report both native query latency and complete Laravel request latency.

## Interactive improvement calculator

Existing SQL latency (ms)

FastSearch latency (ms)

Search requests per day

Existing SQL

250 ms

FastSearch

10 ms

Relative speed

# 25.0×

Latency reduction

# 96.0%

Aggregate request time difference per day

# 6.67 hours

Hypothetical calculations only. Aggregate request latency is not equivalent to CPU time or infrastructure savings.

## Benchmark hardware

Your existing desktop is suitable for initial development:

- Intel Core i5-12400.
- 16 GB RAM.
- SSD.
- Ubuntu Linux.

We should then repeat our benchmarks on a restricted environment with:

- 1 vCPU.
- 512 MB RAM.
- 1 GB RAM.
- 2 GB RAM.

Running the database and application on the same machine is important because that is our actual intended deployment scenario.

# 15. Repository structure

```
laravel-fastsearch/
│
├── engine/
│   ├── package.blood
│   ├── src/
│   │   ├── tokenizer/
│   │   ├── dictionary/
│   │   ├── postings/
│   │   ├── trigram/
│   │   ├── prefix/
│   │   ├── bitmap/
│   │   ├── storage/
│   │   ├── compression/
│   │   ├── query/
│   │   ├── ranking/
│   │   ├── indexing/
│   │   ├── concurrency/
│   │   ├── protocol/
│   │   └── ffi/
│   └── tests/
│
├── src/
│   ├── FastSearchServiceProvider.php
│   ├── FastSearchManager.php
│   │
│   ├── Concerns/
│   │   └── FastSearchable.php
│   │
│   ├── Contracts/
│   │   ├── EngineInterface.php
│   │   └── IndexInterface.php
│   │
│   ├── Engines/
│   │   ├── SocketEngine.php
│   │   ├── EmbeddedEngine.php
│   │   └── DatabaseFallbackEngine.php
│   │
│   ├── Query/
│   │   ├── SearchBuilder.php
│   │   ├── QueryPlanner.php
│   │   └── CandidateResolver.php
│   │
│   ├── Indexing/
│   │   ├── IndexManager.php
│   │   ├── IndexBuilder.php
│   │   ├── DocumentMapper.php
│   │   └── ModelRegistry.php
│   │
│   ├── Synchronization/
│   │   ├── ChangeRepository.php
│   │   ├── SyncWorker.php
│   │   └── ModelObserver.php
│   │
│   ├── Connections/
│   │   ├── SocketConnection.php
│   │   └── FFIConnection.php
│   │
│   ├── Scout/
│   │   └── FastSearchEngine.php
│   │
│   ├── Console/
│   ├── Exceptions/
│   └── Support/
│
├── config/
│   └── fastsearch.php
│
├── database/
│   └── migrations/
│
├── benchmarks/
│   ├── datasets/
│   ├── generators/
│   ├── scenarios/
│   └── results/
│
├── tests/
│   ├── Unit/
│   ├── Feature/
│   ├── Integration/
│   ├── Performance/
│   └── Compatibility/
│
├── docs/
│   ├── architecture.md
│   ├── installation.md
│   ├── eloquent.md
│   ├── synchronization.md
│   ├── performance.md
│   └── security.md
│
├── .github/
│   └── workflows/
│
├── composer.json
├── phpunit.xml
├── README.md
├── CHANGELOG.md
├── CONTRIBUTING.md
├── SECURITY.md
└── LICENSE
```

# 16. Technology compatibility

## Initial targets

| Technology     | Proposed support                    |
| -------------- | ----------------------------------- |
| PHP            | 8.2–8.5, where framework-compatible |
| Laravel        | 11, 12 and 13                       |
| MySQL          | 8.x                                 |
| MariaDB        | Post-MVP                            |
| PostgreSQL     | Phase 2                             |
| SQLite         | Testing and future integration      |
| Linux x86-64   | Primary platform                    |
| Linux ARM64    | Secondary platform                  |
| macOS ARM64    | Development support                 |
| Windows        | Later                               |
| Laravel Scout  | Official package adapter            |
| Laravel Octane | Compatibility testing required      |
| PHP-FPM        | Primary production deployment       |

We should pin a specific Blood compiler version in CI because the language and standard library are still evolving.

# 17. Detailed development roadmap

Compiler feasibility & environment

W1–1

Native indexing engine

W2–3

Persistent index storage

W4–5

Search execution & matching

W5–6

PHP engine client

W7–7

Eloquent integration

W8–9

Synchronization & recovery

W10–11

Benchmarks & hardening

W12–13

Documentation & alpha release

W14–14

Estimated 14-week solo-development schedule for a meaningful alpha, subject to Blood's compiler capabilities.

## Phase 0 - Technical feasibility

Duration: 3–5 working days.

- Install and pin Blood compiler.
- Compile native Linux executable.
- Verify file access and binary serialization.
- Test memory mapping or a compatible native OS interface.
- Test socket communication.
- Test native shared-library exports.
- Create simple PHP-to-engine integration.
- Measure allocation and CPU overhead.
- Compare with SQLite FTS5 on a small dataset.

Acceptance criteria: Native search prototype works from PHP and shows a credible path to competitive performance.

## Phase 1 - Core native indexing

- FS-001: Document and primary-key representation.
- FS-002: UTF-8 text normalization.
- FS-003: Tokenizer.
- FS-004: Term dictionary.
- FS-005: Posting list implementation.
- FS-006: Posting-list intersection.
- FS-007: Posting-list union.
- FS-008: Trigram indexing.
- FS-009: Prefix search.
- FS-010: Index statistics.

Acceptance criteria: Correct search results for a one-million-record synthetic benchmark, with results compared against a reference implementation.

## Phase 2 - Persistent storage

- FS-011: Versioned binary index format.
- FS-012: Compressed posting lists.
- FS-013: Memory-mapped reading.
- FS-014: Immutable segments.
- FS-015: Atomic manifest publication.
- FS-016: Deletion tracking.
- FS-017: Incremental segments.
- FS-018: Segment compaction.
- FS-019: Index integrity verification.
- FS-020: Recovery from interrupted indexing.

Acceptance criteria: Indexes survive process restart without rebuilding, and interrupted writes do not corrupt the previous usable generation.

## Phase 3 - Native engine interface

- FS-021: Engine request protocol.
- FS-022: Unix socket server.
- FS-023: Search requests.
- FS-024: Batch document imports.
- FS-025: Record deletion requests.
- FS-026: Index administration.
- FS-027: Concurrent readers.
- FS-028: Query timeouts.
- FS-029: Memory budgeting.
- FS-030: Health and statistics endpoints.

## Phase 4 - Laravel package

- FS-031: Composer package structure.
- FS-032: Service provider.
- FS-033: Configuration publishing.
- FS-034: Native engine installer.
- FS-035: PHP communication client.
- FS-036: `FastSearchable` trait.
- FS-037: Eloquent search scope.
- FS-038: Model configuration.
- FS-039: Model indexing commands.
- FS-040: SQL fallback engine.
- FS-041: Global-scope verification.
- FS-042: Soft-delete compatibility.
- FS-043: Pagination correctness.
- FS-044: Tenant isolation.
- FS-045: Relationship compatibility.
- FS-046: Laravel Scout adapter.

## Phase 5 - Synchronization

- FS-047: Model observers.
- FS-048: Change-tracking storage.
- FS-049: Transactional change recording.
- FS-050: Incremental synchronization worker.
- FS-051: Idempotent update processing.
- FS-052: Retry handling.
- FS-053: Staleness detection.
- FS-054: Bulk-operation compatibility.
- FS-055: Online index rebuilding.
- FS-056: Synchronization monitoring.

## Phase 6 - Production hardening

- FS-057: Unit and integration tests.
- FS-058: Property-based search correctness tests.
- FS-059: Malformed-input fuzz testing.
- FS-060: Index corruption tests.
- FS-061: Process-crash recovery tests.
- FS-062: Concurrent indexing tests.
- FS-063: Memory leak tests.
- FS-064: Candidate-limit tests.
- FS-065: Authorization and tenant tests.
- FS-066: Realistic benchmark datasets.
- FS-067: Cross-platform binary builds.
- FS-068: GitHub release workflow.
- FS-069: Packagist publishing.
- FS-070: Complete documentation.

# 18. Testing strategy

## PHP testing

- PHPUnit or Pest.
- Orchestra Testbench.
- PHPStan / Larastan.
- Laravel Pint.
- Integration tests with real MySQL.
- Framework-version compatibility matrix.

## Native testing

- Blood's built-in testing framework.
- Property-based testing.
- Differential search tests against SQL.
- Randomized index lifecycle tests.
- Concurrent read/write tests.
- Binary parser fuzzing.
- Fault-injection and recovery tests.

## Mandatory correctness scenarios

1. Search results match the documented search semantics.
2. Pagination does not omit eligible results.
3. Deleted records are not returned.
4. Soft-deleted records respect Laravel scopes.
5. Tenant A cannot access tenant B's records or metadata.
6. Failed transactions do not create committed index changes.
7. Engine failure does not break normal application functionality.
8. An interrupted rebuild preserves the previous index.
9. Concurrent PHP requests cannot corrupt the index.
10. Unsupported searches fall back correctly.

# 19. Release milestones

| Version        | Scope                                                              |
| -------------- | ------------------------------------------------------------------ |
| `v0.0.1`       | Blood feasibility prototype                                        |
| `v0.1.0-alpha` | Persistent exact, prefix and substring search                      |
| `v0.2.0-alpha` | Laravel package and Eloquent integration                           |
| `v0.3.0-beta`  | Incremental updates and automatic synchronization                  |
| `v0.4.0-beta`  | Native filters and improved query planning                         |
| `v0.5.0-beta`  | Relevance ranking and typo tolerance                               |
| `v0.6.0-beta`  | Laravel Scout adapter                                              |
| `v0.7.0-beta`  | PostgreSQL support                                                 |
| `v0.8.0-beta`  | Embedded native PHP integration                                    |
| `v1.0.0`       | Stable production release, after correctness and reliability gates |

# 20. Long-term expansion

Once Laravel FastSearch proves successful, we can separate the core engine into a reusable independent project.

## FastSearch Core

Blood native search engine

Laravel

Core PHP

WordPress

Symfony

Node.js

Python

Go

React Native

Android

But we should not start developing these additional integrations until we establish adoption and benchmark results within Laravel.

# 21. What we should deliberately avoid

To prevent unnecessary development scope:

- Do not build a general-purpose SQL database.
- Do not rewrite the Eloquent ORM.
- Do not build distributed clustering initially.
- Do not add AI or vector search initially.
- Do not build a management dashboard before the core engine.
- Do not implement every Elasticsearch feature.
- Do not build frontend search widgets for the MVP.
- Do not attempt to support every programming language.
- Do not introduce arbitrary native SQL interception.
- Do not claim superior performance without reproducible benchmarks.

We must solve one problem exceptionally well before expanding.

# 22. First proof of concept

Before we spend weeks implementing the full engine, we should build an extremely focused prototype:

Dataset: One million customer records.

Searchable fields:

- Customer name.
- Email address.
- Phone number.

Required functionality:

- Build a persistent trigram index using Blood.
- Perform substring searches.
- Return matching database IDs.
- Call the engine from PHP.
- Retrieve original records through Eloquent.
- Verify search correctness against equivalent SQL.

Compare against:

1. MySQL wildcard search.
2. MySQL FULLTEXT where search semantics are equivalent.
3. SQLite FTS5 trigram search.
4. Meilisearch configured for comparable search functionality.

### Proof-of-concept success criteria

- 100% correctness on the supported reference search cases.
- At least 5× improvement over unoptimized multi-column SQL wildcard search for representative selective queries.
- Competitive performance against mature indexed alternatives.
- Demonstrable memory efficiency under a constrained server environment.
- No requirement for an additional machine.

If Blood cannot provide a meaningful advantage against SQLite FTS5 or another mature native engine, we should reconsider the underlying index implementation before continuing.

# 23. Final product vision

# Laravel FastSearch

Native search acceleration for Eloquent.

```
composer require devravik/laravel-fastsearch
```

```
Product::fastSearch('iphone')
    ->where('status', 'active')
    ->paginate(20);
```

No external search service

No database migration

Native Blood engine

Low memory footprint

Automatic indexing

Eloquent compatible

Open source

SQL fallback

My recommendation is to make substring-search acceleration for MySQL-backed Laravel applications our initial niche. This gives us a specific, widespread problem, measurable performance improvements, a manageable technical scope and a natural path towards becoming a more comprehensive search engine later.