# Changelog

All notable changes to `devravik/laravel-fastsearch` are documented in this file.

## [0.3.0-rc.1] - 2027-01-02 (Feature Freeze)

### Added & Improved (`v0.3.0-beta.17` – `v0.3.0-beta.26` + RC.1)
- **Concurrency & Mapped Storage**:
  - Shared immutable `MappedSegment` metadata, worker-local `mmap` caches, and generation-aware stale mapping cleanup.
  - `FSS1` v2 compact `NUMERIC_INDEX` (`u32` doc IDs), Zstd block-compressed `STORED_DOCS` with bounded `StoredBlockCache` reuse across queries and `export_live_docs_range()`, and strict `flags > 1` `UnsupportedVersion` rejection.
  - Independent `searchableAttributes`, `filterableAttributes`, and `sortableAttributes` configuration in `ScoutIndexSettings` / `ScoutModelMapper`, eliminating redundant numeric exact postings.
- **Correctness & Schema Validation**:
  - Field-restricted fuzzy matching verification (`mmap_doc_has_token_in_fields`), transposition-safe pigeonhole pruning, and sound ASCII bitmask + length pre-filtering for `d=1` / `d=2` dictionary scans.
  - Strict total-order external ID tie-breaking across segments (`compare_external_id_bytes`), deterministic date sorting, and 1,200-doc multi-filter `AND`/`OR`/nested range matrix tests.
  - Persisted `filterable_fields` and `sortable_fields` in `Manifest` / `SnapshotMeta`, returning structured `FIELD_NOT_FILTERABLE`, `FIELD_NOT_SORTABLE`, and `FIELD_NOT_SEARCHABLE` errors translated by `SocketEngine` into actionable `FastSearchException` messages.
  - ISO-8601 date string normalization in `DirectSearchBuilder::normalizeNumeric()` and timezone normalization regression tests (`TimezoneNormalizationTest`) across `UTC`, `Asia/Kolkata`, and `America/New_York`.
  - Live generation invalidation lifecycle test across workers, compaction, and daemon restart (`NativeDaemonTest`).
- **Query Planning & Performance**:
  - `O(limit)` single-term fuzzy fast path, selectivity-based text-vs-filter execution ordering (`mmap_trigram_min_count`), candidate-driven `sort_columns` range probing, and early-stop trigram intersection for long identifier/SKU queries.
- **Deferred to `v0.4.0`**:
  - Filtered fuzzy search (`where`/`forTenant` combined with `fuzzy`), Scout-native facet builder integration (`DirectSearchBuilder::facets()` is already available in Mode C), higher-throughput batch indexing pipeline, additional block compression, advanced relevance ranking, and distributed deployment.

## [0.1.0-alpha] - 2027-01-01

### Added
- **Native Blood `0.0.28` Engine (`engine/`)**:
  - UTF-8-aware normalization, word tokenization, and trigram extraction (`tokenize.blood`).
  - Sorted unique posting-list operations and canonical delta-varint encoding/decoding (`postings.blood`).
  - `SearchIndex` supporting `Exact`, `Prefix`, `Contains` (including `<3`-char queries and trigram false-positive elimination), `Tokens`, upsert superseding, tombstones, compaction, and non-silent truncation (`index.blood`).
  - `FSS1` binary segment format with 24-byte header and CRC32C trailer (`storage.blood`, `docs/index-format.md`).
  - Atomic `manifest.json` generation publication with strict path-traversal validation (`manifest.blood`).
  - Zero-hydration read-only `MappedSegment` (`mmap_ro`) reader serving reads directly from OS page cache (`mapped.blood`).
  - `FSCH` v1 length-prefixed wire protocol (`protocol.blood`, `docs/engine-protocol.md`) and `0600` Unix domain socket daemon (`daemon.blood`) with peer-UID checks, `MSG_NOSIGNAL` (`send_all`), per-request connection handling, and bounded resource limits.
  - Advanced search modules: autocomplete (`suggest`), Damerau-Levenshtein typo tolerance (`search_fuzzy`), field-weighted deterministic ranking (`search_ranked`), `BitSet`, and `FilterIndex` (`advanced.blood`, `filters.blood`).
  - Seeded binary parser fuzzing and byte-by-byte CRC32C corruption tests (`fuzz_tests.blood`).
- **Laravel Package (`src/`, PHP `8.2+`, Laravel `11.x`–`13.x`)**:
  - `FastSearchServiceProvider`, `config/fastsearch.php`, `FastSearchManager`, `FastSearchable` trait (Laravel 13-safe direct closure registration), `ModelRegistry`, `DocumentMapper` (searchable columns only), `IndexBuilder`, `IndexManager`.
  - `QueryPlanner`, `CandidateResolver`, `SearchBuilder` (grouped SQL verification, portable `ESCAPE '!'`, strict non-searchable column rejection, exact pagination/soft-delete/tenant preservation, automatic SQL fallback).
  - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver`, `SyncWorker` (rollback-safe outbox sync with retry tracking).
  - Checksum-verified `BinaryVerifier` and 12 Artisan commands (`install`, `index`, `reindex`, `drop`, `status`, `stats`, `sync`, `compact`, `verify`, `start`, `stop`, `doctor`).
  - PHPUnit suite (`Unit`, `Feature`, `Integration` with live `fastsearchd` and MySQL/MariaDB support).
- **CI & Docs**:
  - GitHub Actions 10-combination PHP `8.2`–`8.5` × Laravel `11`–`13` matrix (`actions/checkout@v5`), `Blood Engine (0.0.28)` job, and Oracle MySQL `8.0`/`8.4` integration job.
  - Documentation under `docs/` (`architecture.md`, `installation.md`, `eloquent.md`, `synchronization.md`, `security.md`, `performance.md`, `upgrade-guide.md`, `compatibility.md`, `engine-protocol.md`, `index-format.md`, ADRs).
