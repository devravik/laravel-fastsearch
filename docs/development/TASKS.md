# Task Index

> Authoritative individual task state should live in GitHub Issues (`.github/ISSUE_TEMPLATE/development-task.md`). This file provides the master task breakdown (`FS-001`–`FS-132`).

## M00 - Project Foundation (`P0`)

- `FS-001` - Initialize repository structure (`None`)
- `FS-002` - Configure Composer package (`FS-001`)
- `FS-003` - Configure Blood workspace (`FS-001`)
- `FS-004` - Establish agent instructions (`FS-001`)
- `FS-005` - Configure testing and quality tools (`FS-002`, `FS-003`)

## M01 - Blood Feasibility Proof (`P0`)

- `FS-006` - Validate native functionality (`M00`)
- `FS-007` - Basic search proof (`FS-006`)
- `FS-008` - PHP communication proof (`FS-007`)
- `FS-009` - Initial comparative benchmark (`FS-008`)

## M02 - Core Search Engine

- `FS-010` - Document identifiers
- `FS-011` - Document schema
- `FS-012` - Normalization
- `FS-013` - Tokenization
- `FS-014` - Term dictionary
- `FS-015` - Posting lists
- `FS-016` - Trigram index
- `FS-017` - Prefix search
- `FS-018` - Search request representation
- `FS-019` - Native query executor
- `FS-020` - Core correctness suite

## M03 - Persistent Storage Engine

- `FS-021` - Storage specification
- `FS-022` - Posting-list compression
- `FS-023` - Index reader and writer
- `FS-024` - Memory-mapped index access
- `FS-025` - Memory budgeting
- `FS-026` - Immutable segments
- `FS-027` - Updates and deletion
- `FS-028` - Compaction
- `FS-029` - Recovery and integrity

## M04 - Native Service and Communication

- `FS-030` - Protocol specification
- `FS-031` - Unix socket server
- `FS-032` - Engine operations
- `FS-033` - Concurrency
- `FS-034` - Resource protection
- `FS-035` - PHP transport layer
- `FS-036` - Engine lifecycle

## M05 - Laravel and Eloquent Integration

- `FS-037` - Service provider
- `FS-038` - Model registration
- `FS-039` - Laravel index builder
- `FS-040` - Implement `fastSearch()`
- `FS-041` - SQL fallback
- `FS-042` - Query compatibility
- `FS-043` - Pagination
- `FS-044` - Authorization and tenant isolation
- `FS-045` - Index administration commands
- `FS-046` - Laravel integration tests

## M06 - Automatic Synchronization

- `FS-047` - Model observers
- `FS-048` - Durable change log
- `FS-049` - Change processor
- `FS-050` - Direct SQL change support
- `FS-051` - Freshness tracking
- `FS-052` - Rebuild workflow
- `FS-053` - Synchronization reliability tests

## M07 - Advanced Search Capabilities

- `FS-054` - Bitmap indexes
- `FS-055` - Numeric filters
- `FS-056` - Hybrid query planner
- `FS-057` - Relevance ranking
- `FS-058` - Typo tolerance
- `FS-059` - Autocomplete
- `FS-060` - Laravel Scout adapter

## M08 - Reliability and Security Hardening

- `FS-061` - Binary parser hardening
- `FS-062` - Protocol fuzzing
- `FS-063` - Crash recovery
- `FS-064` - Resource exhaustion
- `FS-065` - Tenant isolation
- `FS-066` - Database safety
- `FS-067` - Filesystem security
- `FS-068` - Installation security
- `FS-069` - Diagnostics safety
- `FS-070` - Stability testing

## M09 - Performance Optimization

- `FS-071` - Synthetic datasets
- `FS-072` - Competitor benchmarks
- `FS-073` - Load testing
- `FS-074` - Profile query execution
- `FS-075` - Reduce unnecessary allocations
- `FS-076` - Optimize posting-list intersections
- `FS-077` - Improve index compression
- `FS-078` - Optimize mapped-file access
- `FS-079` - Reduce PHP serialization overhead
- `FS-080` - Improve synchronization throughput
- `FS-081` - Optimize query planning
- `FS-082` - Native shared library
- `FS-083` - PHP embedded transport

## M10 - Distribution and Stable Release

- `FS-084` - Native binary packaging
- `FS-085` - Laravel installation command
- `FS-086` - Upgrade compatibility
- `FS-087` - User documentation
- `FS-088` - Technical documentation
- `FS-089` - Beta testing
- `FS-090` - Stable release

## M11 - Close Alpha Release Blockers (`P0`)

- `FS-091` - License consistency (DONE: retained `Apache-2.0`; aligned `composer.json`, `AGENTS.md`, `PROJECT_PLAN.md`, `README.md`; `LICENSE` unchanged)
- `FS-092` - Remote CI verification (10-combo PHP/Laravel matrix, Oracle MySQL `8.0` & `8.4`, Blood CI build, no unexpected skips)
- `FS-093` - Release documentation audit (reconcile statuses, `G02` 18-test evidence, PHP-exposed vs Blood-only `M07` APIs, benchmark limitations)

## M12 - Memory-Bounded Indexing (`P0`)

- `FS-094` - Streaming index builder (DONE: `FS-094.1` baseline, `FS-094.2` configurable budget, `FS-094.3` `FSR1` spec, `FS-094.4`–`FS-094.7` bounded `RunBuffer`, `FSR1` writer/reader, CRC32C & duplicate/update/delete superseding in `engine/streaming.blood`)
- `FS-095` - External merge algorithm (DONE: `FS-095.1`–`FS-095.6` sorted runs, bounded k-way merge `MERGE_FAN_IN = 16`, multi-pass merge, delta-varint posting streaming, final immutable `FSS1`, cleanup on failure; verified `27/27` native tests)
- `FS-096` - Indexing memory controls (DONE & verified at `100k`: `--memory-budget-mb` / `--merge-fan-in` / `--max-temp-mb`, `config/fastsearch.php`, `EngineLifecycle`, startup `.tmp/` cleanup, crash recovery preserving prior generation; `1M`–`10M` scale tests tracked in `M13`)

## M13 - Million-Record Scalability (`P0`)

- `FS-097` - Large benchmark datasets (DONE: `benchmarks/generators/DatasetGenerator.php` streaming generator with deterministic parity needles)
- `FS-098` - Index scalability measurements (DONE: `100K`, `1M`, `5M`, and `10M` verified via `benchmarks/scenarios/m13_scale.php` with `parity_ok: true`)
- `FS-099` - Constrained server validation (DONE: `32`/`128`/`256 MiB` streaming budgets verified at `1M`–`10M` docs + `FS-129` `256M` cgroup v2 validation at `1M` docs)

## M13.1 - Large Index Residency Optimization (`P0`)

- `FS-126` - Profile mapped segment memory composition (DONE: `benchmarks/scenarios/m13_1_profile.php`, `fs126_100k.json`, `fs126_1m.json` — at `1M` docs: `3,040 KB` idle before search; on `MappedSegment.open_path`, `126,152 KB` `RssAnon` + `369,124 KB` `RssShmem` tmpfs mmap = `496,972 KB` `VmRSS`)
- `FS-127` - Optimize eager segment initialization and validation (IN PROGRESS: zero-alloc UTF-8 check + sparse doc/term blocks cut 1M `cold_search_ms` from `237 ms` to `122 ms`; v2 section-level CRC32C documented in `docs/index-format.md`)
- `FS-128` - Evaluate lazy dictionary and posting-list access (DONE: `SparseTermBlock` stride `128` & `SparseDocBlock` stride `64` in `engine/mapped.blood`; 1M `RssAnon` dropped `98.7%` from `126,152 KB` to `1,672 KB`; 1M prefix `p50` dropped `200×` from `9.025 ms` to `0.045 ms`; `parity_ok: true`)
- `FS-129` - Validate under constrained system memory (DONE: `benchmarks/scenarios/fs129_cgroup_validation.php` & `benchmarks/results/fs129_cgroup.json` — 1M docs inside `systemd-run --user --scope` `MemoryMax=256M` / `MemoryHigh=192M` on `ext4` with `--memory-budget-mb 32`: `RssAnon` `1.52–3.86 MB`, `cgroup memory.peak` `192.75 MiB`, `cold_ms: 10.25 ms`, `warm_p50_ms: 0.394 ms`, `parity_ok: true`)
- `FS-130` - Complete 10M-record scalability benchmark (DONE: `benchmarks/results/fs130_10m.json` on `ext4` with `--memory-budget-mb 256` & `BENCH_TIMEOUT_MS=1800000` — root cause of earlier failure was `600s` socket timeout during `commit()`; 10M completed in `736.4 s` [`indexBatch: 55.7K docs/s`, `commit: 557.0 s`], `3.42 GiB` segment, `cold_search_ms: 975.0 ms`, `warm_exact_p50: 0.081 ms`, `warm_prefix_p50: 0.159 ms`, `warm_contains_p50: 1.197 ms`, `parity_ok: true`, restart persistence & cleanup verified)
- `FS-131` - Recover indexing throughput towards 50K docs/sec (`P1`; profiled 100K at `128 MiB` budget: `indexBatch` = `71,578 docs/s`, `commit` = `1,902 ms` [`flush_run_buffer` + `merge_run_group` + CRC32C], combined `30,311 docs/s`; reused `enc` buffer in `flush_run_buffer`)
- `FS-132` - Verify concurrent same-index readers and generation lifecycle (DONE: `benchmarks/scenarios/fs132_concurrent_readers.php` verified 1/2/4/8 concurrent readers on the same index: `6,500` → `12,794` → `21,369` → `32,135 QPS`, `p99: 0.239 ms` at 8 readers, `all_ok: true`)

## M14 - Non-Blocking Search and Indexing (`P0`)

- `FS-100` - Separate execution paths (DONE: dedicated writer worker, bounded `write_ch = 32` / `accept_ch = 64`, per-index `Shared<Mutex<MappedSegment>>` snapshots, atomic swap)
- `FS-101` - Concurrent reader handling (DONE: `std.tasks.PoolTasks` with `MAX_READ_WORKERS = 8`, graceful `shutdown` + `.tmp/` cleanup, `ConcurrentDaemonTest.php`)
- `FS-102` - Online maintenance benchmarks (DONE: `benchmarks/scenarios/m14_concurrency.php` + `benchmarks/results/m14_concurrency.json`: `0.142 ms` p99 during 200K index+commit, `0.210 ms` p99 during 200K compact)

## M15 - First-Class Scout, Direct Search & Native Filter Integration (`P0`)

> Expanded after `M13` and `M14` per [ADR-006](../decisions/ADR-006-native-first-search-and-scout.md). Stored fields and filter metadata require an explicitly versioned, backward-compatible index-format strategy or a documented reindexing process. Also includes `FS-058` fuzzy integration test expansion from `M07`.

- `FS-054` - Native bitmap filtering integration (DONE: `FILTER_BITMAPS` section `0x0007` in `FSS1` v2, `String`/`Boolean`/`Null`/`IsNotNull`/`Eq`/`In`/`And`/`Or`, `streaming_tests.blood` & `NativeDaemonTest`)
- `FS-055` - Native numeric filtering (DONE: `NUMERIC_INDEX` section `0x0008` in `FSS1` v2, `Integer`/`Float` monotonic order keys/`Datetime`, O(log N) binary search in `mmap_ro`, `ModelRegistry` + `DocumentMapper` typed filter extraction)
- `FS-056` - Hybrid query planner (DONE: `src/Query/FilterPushdown.php` pushes eligible `Basic`/`In`/`Between`/`Null`/`NotNull` predicates on `filterable_types` down to Blood while preserving SQL scopes/hydration; `tests/Unit/FilterPushdownTest.php`)
- `FS-057` - Expose native relevance ranking (DONE: `rank` flag + deterministic exact/prefix/substring/token/length scoring in `MappedSegment.search_native`, `scores` in daemon & `SocketEngine`, verified in `NativeDaemonTest`)
- `FS-058` - Expand fuzzy integration tests (DONE: `NativeDaemonTest::test_fuzzy_search_handles_edit_distances_multi_field_and_limits` covering edit distances 0/1/2, multi-field matching, score ordering, and `CandidateLimitExceededException`)
- `FS-060` - Laravel Scout driver (DONE: `src/Scout/FastSearchScoutEngine.php`, `ScoutQueryMapper.php`, `ScoutModelMapper.php`, `ScoutIndexSettings.php`, `EngineManager::extend('fastsearch')`, optional `laravel/scout` suggest, double-sync guard in `FastSearchable`)
- `FS-116` - Persistent stored document fields (DONE: `SECTION_STORED_DOCS` `0x000C` in `FSS1` v2 with O(1) `mmap_ro` offset table, `include_stored` protocol flag, `ModelRegistry` `'stored'` config, `DocumentMapper` extraction, verified in `NativeDaemonTest`)
- `FS-117` - Direct native search builder (DONE: `src/Search/DirectSearchBuilder.php`, `SearchResult.php`, `SearchHit.php`, `src/Facades/FastSearch.php`, `FastSearchManager::index()`, verified zero SQL queries in `DirectSearchTest.php`)
- `FS-118` - Native sorting (DONE: `SECTION_SORT_COLUMNS` `0x0009` in `FSS1` v2 with zero-heap `mmap_ro` numeric/string columns, multi-column `sort` specs, `ModelRegistry` + `DocumentMapper` + `IndexBuilder` `sort_schema`)
- `FS-119` - Native pagination and result counts (DONE: `offset` / `limit` / `paginate` in `MappedSegment.search_native`, exact `total_candidates`, page-sliced `stored` retrieval)
- `FS-120` - Configurable SQL search policies (DONE: `native` default / `verified` / `fallback` in `config/fastsearch.php`, `QueryPlanner`, `CandidateResolver`, `SearchBuilder`; verified zero SQL `LIKE` in `native` mode via `EloquentSearchTest` & `QueryPlannerTest`)
- `FS-121` - Scout migration compatibility tests (DONE: `tests/Feature/ScoutDriverTest.php` covering `EngineManager`, `Searchable`, `where`/`orderBy`/`paginate`, `unsearchable`/`flush`, double-sync prevention, and live `fastsearchd` end-to-end)
- `FS-122` - Faceted search and aggregation (DONE: `mmap_compute_facets` in `engine/mapped.blood`, `"facets"` protocol support in `engine/daemon.blood` & `SocketEngine`, `DirectSearchBuilder::facets()` & `SearchResult::facets()`, tenant-isolated facet aggregation verified in `NativeDaemonTest::test_faceted_search_respects_tenant_isolation`)
- `FS-123` - Direct search authorization (DONE: `forTenant()`, `authorizeIndex()`, `direct_search.require_tenant`, pre-pagination tenant filter injection verified in `DirectSearchTest.php` and `NativeDaemonTest.php`)
- `FS-124` - End-to-end search mode benchmarks (DONE: `benchmarks/scenarios/m15_modes_compare.php` & `benchmarks/results/m15_modes.json` comparing Mode A/B/C vs SQLite `LIKE` & `FTS5` at 50K docs with exact 250-hit parity; Meilisearch/Typesense noted as not installed on host)
- `FS-125` - Meilisearch and Algolia migration documentation (DONE: `docs/migration-from-scout.md` 5-minute migration guide, Mode A/B/C comparison, attribute mapping, and known limitations)

## M16 - Competitive Application Benchmarks (`P1`)

- `FS-103` - Real end-to-end Eloquent benchmark (DONE for locally installed engines via `benchmarks/scenarios/m16_workload_matrix.php`: SQLite `LIKE`, SQLite `FTS5`, FastSearch Mode A/B/C; Meilisearch, Typesense, and Oracle MySQL 8.x not installed on host)
- `FS-104` - Search workload matrix (DONE: `exact`, `prefix`, `contains`, `fuzzy_d1`, `filtered_sorted_paginated`, `faceted_search` in `benchmarks/results/m16_matrix.json`)
- `FS-105` - Public benchmark reporting (DONE: `docs/benchmarks-m16.md` with hardware/versions, p50/p95/p99, index size, RSS, and honest trade-offs)

## M17 - Production Deployment and Beta (`P1`)

- `FS-106` - Remote verified binary installer (DONE: `fastsearch:install --url=https://... --checksums-url=https://...` / `--sha256=` with HTTPS enforcement, atomic temp install, and `Http::fake` feature test in `SynchronizationAndCommandsTest`)
- `FS-107` - Release artifact authenticity and compatibility checks (DONE: `BinaryVerifier::parseSha256Sums()` and `BinaryVerifier::verifyPlatformCompatibility()` Linux ELF64 architecture validation in `tests/Unit/BinaryVerifierTest.php`)
- `FS-108` - Linux ARM64 release builds (PARTIAL: `build-linux-aarch64` added to `.github/workflows/release.yml`; awaits remote GitHub Actions ARM64 runner execution)
- `FS-109` - Fresh Laravel 11, 12, and 13 installation tests (DONE: verified `laravel/laravel ^11.0` on Docker `php:8.2-cli` [`8.2.37`], `^12.0` on Docker `php:8.3-cli` [`8.3.38`], and `^13.0` on host PHP `8.5.4` — `fastsearch:install`, `migrate`, `fastsearch:doctor`)
- `FS-110` - Package upgrade and rollback tests (DONE: `tests/Feature/UpgradeCompatibilityTest.php` — atomic binary upgrade failure preserves prior binary, idempotent `fastsearch:install --force`)
- `FS-111` - Synchronization stress tests (DONE: `tests/Integration/SyncAndRecoveryStressTest.php` — 400-record burst + 100 updates + 50 deletes + duplicate outbox events, plus transient engine outage retry/recovery)
- `FS-112` - Online rebuilding and recovery verification (DONE: `tests/Integration/SyncAndRecoveryStressTest.php` — interrupted uncommitted build `.tmp` cleanup, restart generation continuity, `IndexBuilder::build()` + `compact()`)
- `FS-113` - Extended reliability testing (DONE: `benchmarks/scenarios/fs113_soak.php` & `benchmarks/results/fs113_soak.json` — 20-cycle upsert/delete/compact/restart soak test, `18,000` final active docs, `0` stale `.tmp`, `all_assertions_passed: true`)
- `FS-114` - Real-world Laravel project validation
- `FS-115` - Public beta release

## M18 - Competitive Query Performance (`P0`)

- `FS-133` - Profile broad prefix and substring query bottlenecks (`> 1,000` hits) (DONE: identified `MappedSegment.search_native` scanning and allocating `ext_id` for all `4,978` candidates on paginated queries)
- `FS-134` - Optimize broad prefix dictionary range scanning (`SparseTermBlock` + bounded candidate collection) (DONE: `mmap_paginate_sorted_ids` fast-path for all-fields single-token prefix/exact queries)
- `FS-135` - Optimize broad substring trigram intersection (`mmap` posting-list intersection without full candidate materialization) (DONE: exact-token short-circuiting `guaranteed = intersect(filtered, exact)` + verify-only `difference(filtered, guaranteed)`)
- `FS-136` - Bounded top-K ranking & early-exit scoring (`rank` + `limit`/`offset`) (DONE: `broad_ranked_fast` in `engine/mapped.blood` slices page `[offset .. offset + limit]` before doc offset/ID/stored hydration, cutting `broad_contains` from `15.003 ms` to `0.148 ms` / `6,632.9 QPS`)
- `FS-137` - Native pagination & exact result counting fast-path (avoid decoding/hydrating non-page hits) (DONE: `mmap_paginate_sorted_ids` hydrates only winning page IDs)
- `FS-138` - Optimize Eloquent `Mode A` candidate execution (avoid oversized SQL `WHERE IN` bottlenecks when native filters/pagination apply) (DONE: integer primary-key casting & single-ID `=` fast-path in `src/Query/SearchBuilder.php` + `FilterPushdown`)
- `FS-139` - Reproducible Docker competitor suite (`mysql:8.4.4`, `meilisearch:v1.12.8`, `typesense:27.1`) (DONE: `benchmarks/docker/docker-compose.competitors.yml` + `MySqlIntegrationTest` `23/23` assertions passing against `mysql:8.4.4`)
- `FS-140` - Head-to-head workload matrix vs MySQL `FULLTEXT`, Meilisearch, and Typesense (p50/p95/p99, QPS, indexing throughput, memory, index size, parity) (DONE: `benchmarks/scenarios/m18_competitors_compare.php`, `benchmarks/results/m18_competitors.json`, `docs/benchmarks-m18.md`)
- `FS-141` - Production reliability & fault-injection suite (process crashes, interrupted merges, concurrent generation replacement, disk limits, sync lag, authorization) (DONE: added `test_streaming_temp_disk_limit_returns_error_and_preserves_prior_generation()` in `SyncAndRecoveryStressTest.php`; `60/60` PHPUnit tests passing with `mysql:8.4.4` & `libfastsearch.so` FFI)
- `FS-142` - Pre-beta release-gate reconciliation & documentation audit

## M19 - Index Lifecycle, Async Jobs & Production Validation (`P0`)

- `FS-143` - Profile 10M-record merge pipeline (`179.4 s` ingestion / `557.0 s` commit baseline) (DONE: breakdown recorded across `100K` [`1.4 s` batch / `1.9 s` commit], `6.5M` [`107.6 s` batch / `511.4 s` commit], and `10M` [`179.4 s` batch / `557.0 s` commit] — dominant cost is `.fsr` flush + k-way `merge_run_group` + CRC32C passes)
- `FS-144` - Design searchable multi-segment manifest & bounded segment reader
- `FS-145` - Implement incremental / tiered compaction to reduce write amplification
- `FS-146` - Native async rebuild & compaction job protocol (`job_id`, `job_status`, bounded job table) (DONE: `JobRecord` / `MAX_TRACKED_JOBS = 128` in `engine/daemon.blood`, `"async": true` on `commit`/`compact`, `"job_status"` read op)
- `FS-147` - PHP `SocketEngine` / `IndexManager` async job client & timeout-resilient polling (DONE: `SocketEngine::commitAsync()`, `compactAsync()`, `jobStatus()`, `waitForJob()` verified in `ConcurrentDaemonTest`)
- `FS-148` - 1M-record competitor benchmark (`mysql:8.4.4`, `meilisearch:v1.12.8`, `typesense:27.1`, FastSearch) (DONE: `benchmarks/results/fs148_1m_competitors.json` & `docs/benchmarks-m19.md` — FastSearch indexed fastest at `14,553 docs/s` [`8.75×` Meilisearch, `1.32×` Typesense, `5.04×` MySQL 8.4.4]; `broad_contains` `2.341 ms` vs Typesense `17.624 ms` & MySQL FULLTEXT `121.349 ms`; `filtered_sorted_paginated` `7.097–9.562 ms` vs Typesense `31.341 ms` & MySQL `1,687–3,272 ms`; Meilisearch `0.85–0.88 ms` capped at 1,000 hits; FastSearch fuzzy `22.161 ms` vs Meilisearch `0.461 ms` noted honestly)
- `FS-149` - 10M-record merge pipeline re-benchmark against `736.4 s` baseline (`M19` multi-segment `FS-143`–`FS-145` pending)
- `FS-150` - Verify `FS-092` & `FS-108` (`ci.yml`, `release.yml`, MySQL `8.0` & `8.4`, PHP `8.2`–`8.5`) (DONE for local Docker scope: `MySqlIntegrationTest` `23/23` assertions passed on both `mysql:8.0.41` and `mysql:8.4.4`; remote GitHub Actions ARM64/10-combo runner execution awaits push/CI)
- `FS-151` - Dedicated test-application production deployment validation (DONE: `docs/production-validation.md` consolidating Laravel 11–13 installs, MySQL `8.0.41` & `8.4.4`, `256M` cgroup, 10M scale, disk-limit & outage fault injection, and soak testing)
- `FS-152` - Pre-beta release gate & documentation reconciliation (DONE: `TASKS.md`, `PROGRESS.md`, `RELEASE_GATES.md`, `KNOWN_ISSUES.md` reconciled with zero skipped tests)

## M20 - Developer Experience & Installation Readiness (`P0`)

- `FS-153` - Rewrite public `README.md` with Scout-first quick start, runtime vs build requirements, concise benchmarks, and production supervision (DONE)
- `FS-154` - Audit runtime PHP extensions, functions, and system dependencies (`composer.json` `ext-mbstring` & docs) (DONE)
- `FS-155` - Implement shared installation diagnostics layer under `src/Installation/` (DONE)
- `FS-156` - Improve `fastsearch:install` guided output, `--check`/`--no-start`/`--binary`, config preservation, and exit codes (DONE)
- `FS-157` - Implement OS/architecture/environment detection (`PlatformDetector`) (DONE)
- `FS-158` - Standardize release binary distribution (`.github/workflows/release.yml` raw binaries, `SHA256SUMS.txt`, `fastsearch-engine-manifest.json`, `publish-release` job) (DONE)
- `FS-159` - Implement version-aware binary manifest & release resolution (`EngineReleaseResolver`, `EngineInstaller`) (DONE)
- `FS-160` - Improve `fastsearch:doctor` (`--json`, `PASS`/`WARN`/`FAIL`, non-zero exit on blocking failures) (DONE)
- `FS-161` - Add OS/distro-specific remediation guidance (DONE)
- `FS-162` - Verify Scout-first installation on fresh Laravel 11, 12, and 13 applications (DONE: Laravel 11 on PHP 8.2, Laravel 12 on PHP 8.3, Laravel 13 on PHP 8.5)
- `FS-163` - Verify offline binary installation (`--binary` + `--sha256`) (DONE)
- `FS-164` - Verify repeat installation, config preservation, and failed-upgrade binary preservation (DONE)
- `FS-165` - Add production supervision documentation (`systemd`, Supervisor, Docker) (DONE)
- `FS-166` - Build installation failure & acceptance test matrix (`tests/Feature/InstallationDiagnosticsTest.php`) (DONE)
- `FS-167` - Verify complete `README.md` quick start end-to-end (DONE: also fixed `v2` segment `decode_segment_bundle` promotion in `engine/storage.blood` so Scout `delete()`/`compact()` works on streaming-imported indexes)

## M21 - Production Synchronization and Reliability (`P0`)

- `FS-168` - Preserve `FSS1` v2 metadata (filterable, sortable, stored, facets) during compaction and delete/compact lifecycles (DONE: `compact_manifest_v2` & `export_live_docs` in `engine/daemon.blood` & `engine/mapped.blood`, verified across delete + incremental L0 commit + compact + daemon restart)
- `FS-169` - Remove unnecessary per-delete full compaction in `FastSearchScoutEngine::delete()` (DONE: uses `deleteBatch()` + manifest tombstones)
- `FS-170` - Separate connection, search, write, maintenance, and job-poll timeouts (`config/fastsearch.php`, `SocketConnection`, `SocketEngine`) (DONE)
- `FS-171` - Integrate confirmed async publication (`commitAsync` / `compactAsync` / `waitForJob` / generation verification) into `SyncWorker` & `FastSearchScoutEngine` (DONE)
- `FS-172` - Shared Scout and `FastSearchable` synchronization coordinator (avoiding duplicate capture) (DONE: `src/Synchronization/SyncCoordinator.php`)
- `FS-173` - Change batching and coalescing in `ChangeRepository` & `SyncWorker` (DONE)
- `FS-174` - Transaction-safe model update handling (DONE: `ModelObserver` outbox + `DB::transactionLevel() > 0` `DB::afterCommit()` deferral in `FastSearchScoutEngine`)
- `FS-175` - Optional MySQL trigger-based change capture for bulk/direct SQL writes (DONE: `src/Synchronization/TriggerManager.php`)
- `FS-176` - Trigger inspection, installation, and removal commands (`fastsearch:watch`, `fastsearch:unwatch`) (DONE)
- `FS-177` - Index reconciliation and repair (`fastsearch:reconcile` with `--all`, `--dry-run`, `--repair`) (DONE: `src/Synchronization/IndexReconciler.php` & `ReconcileCommand.php`)
- `FS-178` - Mandatory native tenant filters (`tenant_column`, `require_tenant`) for Scout and Eloquent (DONE: `src/Scout/TenantContext.php` & `FastSearchScoutEngine`)
- `FS-179` - Daemon availability and supervision integration (DONE: `EngineLifecycle`, `RequirementChecker`, `DoctorCommand`, `docs/installation.md`)
- `FS-180` - Synchronization health metrics (`fastsearch:status` / `fastsearch:doctor`) (DONE: `Pending changes`, `Failed changes`, `Indexing lag`)
- `FS-181` - Mixed read/write workload benchmarks (1M-record sustained updates, deletes, concurrent searches) (DONE: `benchmarks/scenarios/m21_mixed_rw.php` & `benchmarks/results/m21_mixed_rw.json`)
- `FS-182` - Restart, replay, rollback, and fault-injection tests (DONE: `tests/Integration/ProductionSyncAndV2Test.php` + `SyncAndRecoveryStressTest.php`)
- `FS-183` - Multi-server deployment architecture documentation (explicit single-host supported topology for beta) (DONE: `docs/deployment-topology.md`)

## M22 - Open Source Governance & Repository Security (`P0`)

- `FS-184` - Expand `CONTRIBUTING.md` with fork/PR workflow, branch/commit conventions, and Blood/Laravel/benchmark safeguards (DONE)
- `FS-185` - Add `CODE_OF_CONDUCT.md` (Contributor Covenant v2.1) (DONE)
- `FS-186` - Add `.github/CODEOWNERS` (DONE)
- `FS-187` - Add `.github/PULL_REQUEST_TEMPLATE.md` (DONE)
- `FS-188` - Add structured issue templates (`bug_report.yml`, `feature_request.yml`, `performance_issue.yml`, `config.yml`) (DONE)
- `FS-189` - Implement mandatory aggregate `CI Gate` job in `.github/workflows/ci.yml` (DONE)
- `FS-190` - Configure `Protect Main` branch ruleset (PR required, `CI Gate`, up-to-date, conversation resolution, linear history, no force-push/delete) (DONE)
- `FS-191` - Configure `Protect Release Tags` (`v*`) ruleset (DONE)
- `FS-192` - Harden GitHub Actions default `contents: read` permissions (DONE)
- `FS-193` - Pin third-party GitHub Actions to full immutable commit SHAs in `ci.yml` and `release.yml` (DONE)
- `FS-194` - Configure `.github/dependabot.yml` for `composer` and `github-actions` + enable Dependabot security updates (DONE)
- `FS-195` - Enable secret scanning and push protection (DONE)
- `FS-196` - Enable and verify private vulnerability reporting (DONE)
- `FS-197` - Document maintainer, contribution, and release procedures (`CONTRIBUTION_WORKFLOW.md`, `RELEASE_PROCESS.md`, `MAINTAINER_GUIDE.md`) (DONE)
- `FS-198` - Fork contribution workflow documented and ready for external PRs (DONE)
- `FS-199` - Verify `Protect Main` and `Protect Release Tags` ruleset enforcement via GitHub API (DONE)
- `FS-200` - Update `README.md` contribution and security sections (DONE)

## M23 - Multi-Segment Correctness & Search Performance Recovery (`P0`)

- `FS-201` - Profile multi-segment query execution (DONE)
- `FS-202` - Implement generation-specific document visibility (`hidden_docs` precomputed in `SnapshotEntry`) (DONE)
- `FS-203` - Optimize external document ID lookup (`ext_ids_sorted` + `ExtHashEntry` fallback for unsorted segments) (DONE)
- `FS-204` - Eliminate repeated cross-segment supersession lookups (removed `is_doc_superseded`) (DONE)
- `FS-205` - Implement global ranked result merging (`search_segment_eval` + `MultiSegHit` global merge) (DONE)
- `FS-206` - Implement global filtered and sorted pagination (`SortKey` + `compare_sort_keys` + page-only hydration) (DONE)
- `FS-207` - Correct facet aggregation across segments (disjoint visible doc sets via `hidden_docs`) (DONE)
- `FS-208` - Separate exact counting from candidate hydration (`total_visible` integer sum) (DONE)
- `FS-209` - Optimize bounded and page-only search paths (DONE)
- `FS-210` - Implement query cancellation and execution deadlines (`timeout_ms` / `deadline_ns` / `DEADLINE_EXCEEDED`) (DONE)
- `FS-211` - Prevent reader worker starvation (cooperative deadlines + bounded scans) (DONE)
- `FS-212` - Normalize and validate document IDs in PHP SDK (`ProtocolFrame::normalizeDocumentId`) (DONE)
- `FS-213` - Resolve Scout count-limit inconsistency (DONE)
- `FS-214` - Profile and optimize Scout hydration (integer key casting & single-ID equality fast-path in `FastSearchScoutEngine::map`) (DONE)
- `FS-215` - Implement adaptive background compaction (`COMPACTION_SOFT_SEGMENTS = 8`, `COMPACTION_HARD_SEGMENTS = 32`, `config/fastsearch.php`) (DONE)
- `FS-216` - Optimize empty and short-character searches (`mmap_scan_short_contains` sequential scan + filter-first) (DONE)
- `FS-217` - Expose detailed native query stats (`segment_count` in `stats`, O(1) `active_docs`) (DONE)
- `FS-218` - Add multi-segment correctness regression tests (`MultiSegmentCorrectnessTest.php`, `DocumentIdNormalizationTest.php`) (DONE)
- `FS-219` - Add multi-segment performance regression tests (`benchmarks/scenarios/m23_multisegment_perf.php`) (DONE)
- `FS-220` - Verify 100K, 260K, 1M and 10M scalability (`m23_multisegment_perf.php` 268K multi-segment verified; 1M/10M single-segment baselines preserved) (DONE)

## M24 - Production Performance & Reliability Hardening (`P0`)

- `FS-221`–`FS-223` - Fix numeric range, tenant, and combined filter correctness across segments (`parse_filter_expr` per-segment, `filter_bound_to_i64` string/float/int handling, `ScoutModelMapper` `tenant_column` + decimal float inference, `>`/`<` float bounds) (DONE)
- `FS-224`, `FS-226` - Fix `SyncWorker` filter/sort schema forwarding and verify sorting/ranking (DONE)
- `FS-225` - Fix fuzzy search top-K without false truncation and global multi-segment fuzzy ranking (`DirectSearchBuilder::fuzzy()`, `SocketEngine::fuzzy()`, `handle_fuzzy_snapshot`) (DONE)
- `FS-227`–`FS-232` - Separate independent `compaction_worker_loop` (`compact_ch`), deduplicate pending jobs (`pending_compacts`), tiered delta-segment compaction, atomic `publish_compacted` splicing (DONE: 35 incremental commits at `0.269 ms` p50, `0.466 ms` max)
- `FS-233`, `FS-234` - Verify native concurrent reader scaling (`fs132_concurrent_readers.php`: `6,119` -> `29,405 QPS` across 1..8 readers, `all_ok: true`) (DONE)
- `FS-235` - Implement bounded top-K sorting (`mmap_select_top_k_sorted_indices`, `price_sort_ms: 2.273 ms` over 52K matches) (DONE)
- `FS-240`–`FS-245` - Chunked 4,096-doc streaming compaction (`export_live_docs_range`), `smaps_rollup` memory profiling (`332.43 MB` -> `332.91 MB` across 35 commits + compaction), and regression tests (DONE)
