# Development Progress

## Current milestone

**`M15` (`G15`) Complete** (except `FS-058` fuzzy integration test expansion carried as `P1`) — **`M15` Stages A–G (`FS-120`, `FS-054`–`FS-057`, `FS-060`, `FS-116`–`FS-125`)**, `M13.1` (`FS-126`, `FS-128`, `FS-132`), and `M14` (`G14`) verified. Next: `M13.1` (`FS-129`–`FS-131`), `M11` (`FS-092`), and `M16`/`M17`. See [`docs/streaming-indexing.md`](../streaming-indexing.md) and [`RELEASE_GATES.md`](RELEASE_GATES.md).

Gates `G00`–`G04`, `G08` (alpha), and `G09` (100k native/IPC scope) are passed. `FS-091` (`Apache-2.0` alignment), `FS-093` documentation audit, and `FS-094`–`FS-096` streaming external-merge indexing (`100k` verified) are complete. `FS-092` awaits remote GitHub Actions execution; `M13` covers `1M`–`10M` scale validation and throughput tuning.

## Completed

- `FS-001`–`FS-005` - Repository, Composer (`php: ^8.2`, Laravel `11–13`), Blood `0.0.28` native toolchain (`FS-003.5`), instructions, Pint/Larastan/PHPUnit/CI (10-combo matrix, `actions/checkout@v5`, Oracle MySQL `8.0`/`8.4` service job)
- `FS-006`–`FS-009` (`M01` / `G01`) - Native Blood build (`fastsearchd`), search proof, live PHP ↔ Blood Unix socket IPC (`tests/Integration/NativeDaemonTest.php`), comparative benchmarks (`benchmarks/scenarios/m01_compare.php`, `benchmarks/results/m01_latest.json`)
- `FS-010`–`FS-020` (`M02` / `G02`) - Blood core engine (`tokenize.blood`, `postings.blood`, `index.blood`, `engine_tests.blood`): 18/18 native tests passed
- `FS-021`–`FS-029` (`M03` / `G03`) - `docs/index-format.md` v1, canonical delta-varint postings, `FSS1` bundle + CRC32C, `engine/manifest.blood`, `engine/mapped.blood` (`MappedSegment` zero-hydration `mmap_ro` reader)
- `FS-030`–`FS-036` (`M04` / `G04`) - `docs/engine-protocol.md` v1, `engine/protocol.blood`, `engine/daemon.blood` (`0600` Unix socket, peer-UID, `send_all` `MSG_NOSIGNAL`, per-request connections, bounded limits, `MappedSegment` swap on commit/compact, `suggest`/`fuzzy` opcodes), PHP `ProtocolFrame`/`SocketConnection`/`SocketEngine`/`EngineLifecycle`
- `FS-037`–`FS-046` (`M05`) - Laravel config, service provider, `FastSearchable`, PHP 8.2 `readonly` service classes, 12 Artisan commands, SQLite `:memory:` and `11.8.6-MariaDB` differential/security/fallback tests, portable `ESCAPE '!'`
- `FS-047`–`FS-049`, `FS-051`, `FS-052` (`M06`) - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver`, `SyncWorker`, InnoDB rollback/retry tests
- `FS-054`, `FS-055`, `FS-057`–`FS-059` (`M07` partial — see API exposure note below):
  - **Exposed in daemon + PHP (`EngineInterface` / `SocketEngine`)**: `suggest` (autocomplete), `fuzzy` (Damerau-Levenshtein typo tolerance).
  - **Blood-only (not yet exposed in PHP/daemon)**: `search_ranked` (`engine/advanced.blood`), `BitSet` and `FilterIndex` (`engine/filters.blood`).
- `FS-093` (`M11` docs audit) - Reconciled `G02` evidence (15 → **18** native tests), clarified PHP-exposed vs Blood-only `M07` APIs, documented benchmark limitations (`docs/performance.md`), added `M11`–`M17` (`FS-091`–`FS-115`) to `TASKS.md` and `ROADMAP.md`
- `FS-091` (`M11`) - Aligned `composer.json`, `AGENTS.md`, `PROJECT_PLAN.md`, and `README.md` to `Apache-2.0` (retaining `LICENSE` unchanged)
- `FS-094`–`FS-096` (`M12` core verified at `100k`) - Implemented `engine/streaming.blood` (`RunBuffer`, `FSR1` run writer/reader with CRC32C, multi-pass k-way external merge to immutable `FSS1`, `StreamingBuilder`, `max_temp_bytes`, crash-recovery `.tmp/` cleanup), daemon `--memory-budget-mb` / `--merge-fan-in` / `--max-temp-mb` CLI flags, and Laravel `config/fastsearch.php` + `EngineLifecycle` wiring (`27/27` native tests; `100k` `VmHWM` **`109.0 MiB`** at `128 MiB` budget / **`45.6 MiB`** at `8 MiB` budget vs `317.0 MiB` baseline; `m01_compare.php` `0.017 ms` IPC p50, `815.76×` vs SQLite `LIKE`, `parity_ok: true`, `39,008.7 docs/sec`)
- `FS-097`–`FS-099` (`M13` / `G13`) - Implemented streaming `DatasetGenerator` (`benchmarks/generators/DatasetGenerator.php`) and `benchmarks/scenarios/m13_scale.php`; optimized `flush_run_buffer` (`add_run_posting_monotonic`, eliminating per-doc `Set<str>` allocations) and raised `MAX_SEGMENT_TERMS` to `50,000,000`; verified `100K` (`33,202.7 docs/sec`), `1M` (`22,255.3 docs/sec` at `128 MiB` budget, `21,865.5 docs/sec` at `32 MiB`, `0.081 ms` warm contains p50), and `5M` (`23,126.8 docs/sec`, `1.72 GiB` segment, `0.305 ms` warm contains p50, `0.067 ms` warm exact p50, `parity_ok: true`). `10M` deferred on this host due to `4.5 GiB` available RAM (`MappedSegment` RSS ~`2.1 GiB` at `5M`).
- `FS-100`–`FS-102` (`M14` / `G14`) - Implemented concurrent reader/writer architecture in `engine/daemon.blood` (`std.tasks.PoolTasks`, `MAX_READ_WORKERS = 8`, bounded `accept_ch = 64` and `write_ch = 32` with `BUSY` backpressure, dedicated writer worker, per-index `Shared<Mutex<MappedSegment>>` snapshots with atomic generation swap and `release_with` cleanup, graceful `shutdown` wakeup + `.tmp/` cleanup); verified via `tests/Integration/ConcurrentDaemonTest.php` and `benchmarks/scenarios/m14_concurrency.php` (`idle` p50/p95/p99: `0.026`/`0.033`/`0.074 ms`; `during 200K index+commit`: **`0.050`/`0.092`/`0.142 ms`** across 2,672 samples; `during 200K compact`: **`0.089`/`0.156`/`0.210 ms`** across 2,048 samples).
- `FS-126` (`M13.1` memory profile) - Profiled `MappedSegment` memory composition at `100K` and `1M` (`benchmarks/scenarios/m13_1_profile.php`, `benchmarks/results/fs126_1m.json`): `cold_before_search` is `3,040 KB` `VmRSS`; `index_batch` peak `VmHWM` is `69,680 KB` (`45,308 KB` `RssAnon`); `cold_after_search` jumps to `496,972 KB` `VmRSS` (`126,152 KB` `RssAnon` from eager `doc_internal_ids`/`doc_offsets`/`term_offsets` heap maps + `369,124 KB` `RssShmem` from full-file CRC32C mmap fault-in on tmpfs).
- `FS-120` (`M15` Stage A) - Implemented configurable SQL search policies (`native` default, `verified`, `fallback`) across `config/fastsearch.php`, `QueryPlanner`, `CandidateResolver`, `SearchBuilder`, and `FastSearchManager`; verified `native` executes zero SQL `LIKE` queries and throws explicit exceptions on engine unavailability, candidate truncation, stale index, active transaction, or unsupported mode (`QueryPlannerTest`, `EloquentSearchTest`, `35/37` PHPUnit passed, `phpstan` 0 errors, `pint` passed).
- `FS-128` & `FS-132` (`M13.1` residency & reader scaling) - Replaced eager `doc_internal_ids`/`doc_offsets`/`term_offsets` heap maps in `engine/mapped.blood` with `SparseDocBlock` (`stride=64`) and `SparseTermBlock` (`stride=128`), cutting 1M `RssAnon` by **98.7%** (`126,152 KB` → **`1,672 KB`**), halving 1M `cold_search_ms` (`237 ms` → **`122 ms`**), and speeding up 1M prefix search **200×** (`9.025 ms` → **`0.045 ms`** p50, `parity_ok: true`); verified 1/2/4/8 concurrent same-index readers via `fs132_concurrent_readers.php` (`32,134.6 QPS` at 8 readers, `p99: 0.239 ms`, `all_ok: true`). Documented extensible v2 section-directory format in `docs/index-format.md`.
- `FS-054` & `FS-055` (`M15` Stage A) - Implemented persistent typed filter indexes (`String`, `Integer`, `Float` via monotonic `encode_f64_order_key`, `Boolean`, `Datetime`, `Null`/`IsNotNull`, `Eq`, `In`, `Range`, `And`/`Or`) using `FSS1` v2 Section Directory (`FILTER_BITMAPS` `0x0007` + zero-heap binary-searched `NUMERIC_INDEX` `0x0008`) across `filters.blood`, `storage.blood`, `streaming.blood`, `mapped.blood`, `daemon.blood`, `ModelRegistry`, `DocumentMapper`, `IndexBuilder`, and `SocketEngine`; verified with `28/28` native Blood tests (`0` lint findings), `36/38` PHPUnit (`256` assertions), `phpstan` 0 errors, and `pint` passed.
- `FS-056` & `FS-116` (`M15` Stage B) - Implemented hybrid Eloquent filter pushdown (`src/Query/FilterPushdown.php`, `CandidateResolver`, `FastSearchManager`, `FilterPushdownTest.php`) and persistent stored document fields (`SECTION_STORED_DOCS` `0x000C` in `FSS1` v2 with O(1) `mmap_ro` offset table, `include_stored` search flag, `ModelRegistry` `'stored'` config, `DocumentMapper` extraction); verified with `28/28` native Blood tests (`0` lint findings), `39/41` PHPUnit (`262` assertions), `phpstan` 0 errors (38 files), and `pint` passed.
- `FS-057`, `FS-118` & `FS-119` (`M15` Stage C) - Implemented native relevance ranking (`rank` + `scores`), zero-heap `SECTION_SORT_COLUMNS` (`0x0009` in `FSS1` v2, multi-column asc/desc numeric & string sorting), and native `offset`/`limit`/`paginate` with exact `total_candidates` and page-sliced stored document retrieval across `storage.blood`, `streaming.blood`, `mapped.blood`, `daemon.blood`, `ModelRegistry`, `DocumentMapper`, `IndexBuilder`, `EngineInterface`, and `SocketEngine`; verified with `28/28` native Blood tests (`0` lint findings), `40/42` PHPUnit (`271` assertions), `phpstan` 0 errors (38 files), and `pint` passed.
- `FS-117` & `FS-123` (`M15` Stage D) - Implemented Direct Index Search (`src/Search/DirectSearchBuilder.php`, `SearchResult.php`, `SearchHit.php`, `src/Facades/FastSearch.php`, `FastSearchManager::index()`) and pre-pagination tenant/authorization enforcement (`forTenant()`, `authorizeIndex()`, `direct_search.require_tenant`); verified zero SQL queries, exact tenant-scoped `total()`/`hits()`, and live `fastsearchd` integration (`43/45` PHPUnit passed, `290` assertions, `phpstan` 0 errors on 42 files, `pint` passed).
- `FS-060` & `FS-121` (`M15` Stage E) - Implemented first-class Laravel Scout driver (`src/Scout/FastSearchScoutEngine.php`, `ScoutQueryMapper.php`, `ScoutModelMapper.php`, `ScoutIndexSettings.php`, `EngineManager::extend('fastsearch')`), optional `laravel/scout` suggest, double-sync guard in `FastSearchable`, and incremental `FSS1` v2 segment seeding (`seed_streaming_builder_from_segment`) in `engine/daemon.blood`; verified with `28/28` native Blood tests (`0` lint findings), `47/49` PHPUnit (`348` assertions, including live `fastsearchd` Scout pagination), `phpstan` 0 errors (46 files), and `pint` passed.
- `FS-122`, `FS-124` & `FS-125` (`M15` Stages F & G) - Implemented native faceted search (`mmap_compute_facets` in `engine/mapped.blood`, `"facets"` in `engine/daemon.blood` & `SocketEngine`, `DirectSearchBuilder::facets()` & `SearchResult::facets()`, tenant-isolated facet aggregation verified in `NativeDaemonTest::test_faceted_search_respects_tenant_isolation`), end-to-end search mode benchmark (`benchmarks/scenarios/m15_modes_compare.php`, `benchmarks/results/m15_modes.json`: at 50K docs, Mode C `0.597 ms` p50 with 0 SQL queries, Mode B Scout `0.782 ms` p50 with 1 SQL query, Mode A Eloquent `18.397 ms` p50 vs SQLite `LIKE` `13.344 ms` and `FTS5` `78.997 ms`), and Scout migration guide (`docs/migration-from-scout.md`); verified with `28/28` native Blood tests (`0` lint findings), `48/50` PHPUnit (`356` assertions, `2` FFI/MySQL env skips), `phpstan` 0 errors (46 files), and `pint` passed.
- `FS-061`, `FS-062`, `FS-064`, `FS-067`, `FS-068` (`M08` subset) - `engine/fuzz_tests.blood` (64-seed fuzz sweep, byte-by-byte CRC32C bit-flip rejection, path-traversal rejection), peer-UID verification, `BinaryVerifier` + `fastsearch:install` SHA-256 verification (`tests/Unit/BinaryVerifierTest.php`)
- `FS-072`, `FS-075`, `FS-078` (`M09` / `G09`) - Zero-copy indexing (`72k docs/sec`), cold `MappedSegment` serving (`2.17 MiB` idle, `32.4–40.7 MiB` cold RSS at 100k), and 4-way 100k competitor benchmark (`benchmarks/scenarios/competitor_compare.php`, `benchmarks/results/competitor_100k.json`: **`4,443×`** vs `11.8.6-MariaDB LIKE`, **`810×`** vs SQLite `LIKE`, **`2.06×`** vs in-process SQLite FTS5 trigram over Unix socket IPC)
- `FS-082`, `FS-083` (stateless C ABI + FFI binding) - `engine/cabi.blood`, `src/Connections/FFIConnection.php`, `tests/Integration/FfiLibraryTest.php` verified live via `php -d ffi.enable=1` against `libfastsearch.so` (`137K`)
- `FS-084` (Linux x86-64 release packaging workflow) - `.github/workflows/release.yml` building release `fastsearchd`, `libfastsearch.so`, `fastsearch.h`, and `SHA256SUMS.txt` on `v*` tags
- `FS-085` (local verified binary mode), `FS-086`–`FS-088` (`M10` docs) - `fastsearch:install`, `fastsearch:benchmark` (13 Artisan commands total), `CHANGELOG.md`, `SECURITY.md`, `CONTRIBUTING.md`, `docs/upgrade-guide.md`, `docs/installation.md`, `docs/eloquent.md`, `docs/synchronization.md`, `docs/security.md`, `docs/performance.md`, updated `README.md`

## Remaining / Priority Order (`M11`–`M17`)

1. **`M11` (`FS-092`)**: remote CI run of 10-combo PHP/Laravel matrix + Oracle MySQL `8.0`/`8.4` + Blood job
2. **`M13` (`FS-097`–`FS-099`)**: `1M` / `5M` / `10M` datasets, throughput optimization (`39K` → `50K+ docs/sec`), and constrained VPS validation (512 MB–4 GB)
3. **`M14` (`FS-100`–`FS-102`)**: separate read/write execution paths, concurrent readers, online maintenance tail-latency benchmarks
4. **`M15` (`FS-054`–`FS-058`, `FS-060`, `FS-116`–`FS-125`)**: first-class Laravel Scout driver, Direct Index Search, native-first SQL policies (`native` default / `verified` / `fallback`), stored docs, native filtering/ranking/sorting/pagination, and direct-search authorization (see [ADR-006](../decisions/ADR-006-native-first-search-and-scout.md))
5. **`M16` (`FS-103`–`FS-105`)**: end-to-end Eloquent benchmarks vs MySQL `FULLTEXT`, Scout DB, FTS5, Meilisearch, Typesense
6. **`M17` (`FS-106`–`FS-115`)**: remote verified installer, ARM64 releases, fresh Laravel 11–13 installs, sync stress tests, beta release
- `FS-004.8` (`laravel/boost`): deferred to dev/test Laravel fixture app setup

## Validation

- Native Blood (`engine/`, `blood 0.0.28`, NDK 29 `clang 20.0.0` / `lld 20.0.0`):
  - `blood check`: `ok: check`
  - `blood lint`: `ok: 0 lint findings`
  - `blood test --engine native --all-reaching`: `ok listed=0 picked=27 executed=27 passed=27 failed=0 skipped=0 refused=0`
  - `blood build -o /tmp/fastsearchd`: `ok: built fastsearch_engine.main -> /tmp/fastsearchd`
  - `blood build --emit cdylib --emit-header /tmp/fastsearch.h -o /tmp/libfastsearch.so`: `ok: built fastsearch_engine -> /tmp/libfastsearch.so`
- PHP (`PHP 8.5.4`, `laravel/framework v13.50.0`, `orchestra/testbench 11.5.1`):
  - `composer validate --strict`: valid
  - `vendor/bin/pint --test`: `passed`
  - `vendor/bin/phpstan analyse --memory-limit=512M` (level 8): `[OK] No errors` (37 files)
  - `php -d ffi.enable=1 vendor/bin/phpunit` (with live `FASTSEARCH_BINARY` and `FASTSEARCH_LIBRARY`): `31/32` passed (`180` assertions, `0.299 s`, `1` skipped: `MySqlIntegrationTest` without env credentials)
- 4-way 100k Competitor Benchmark (`benchmarks/results/competitor_100k.json`, `parity_ok: true`):
  - `11.8.6-MariaDB` InnoDB `LIKE`: p50 `75.534 ms` / p95 `76.869 ms` (`4,443×` slower than `fastsearchd` IPC)
  - SQLite `3.46.1` `LIKE`: p50 `13.775 ms` / p95 `14.042 ms` (`810×` slower than `fastsearchd` IPC)
  - SQLite `3.46.1` FTS5 (`trigram`): p50 `0.035 ms` / p95 `0.038 ms` (`2.06×` slower than `fastsearchd` IPC)
  - Blood `fastsearchd` (`MappedSegment` cold `mmap_ro` + IPC): p50 **`0.017 ms`** / p95 **`0.021 ms`** (native **`0.001 ms`**), `71,866.4 docs/sec`, `2.17 MiB` idle RSS, `40.7 MiB` cold serving RSS

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).
- Native-first text search (`native` default policy), first-class Laravel Scout driver, and Direct Index Search - see [ADR-006](../decisions/ADR-006-native-first-search-and-scout.md).

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
