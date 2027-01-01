# Laravel FastSearch `v0.3.0-beta` Release Notes (Draft)

> **Note**: This document is a pre-release draft. No public release, Git tag, or Packagist publication has been created.

## Highlights

- **Three Unified Search Modes** powered by the Blood `0.0.28` native engine:
  - **Mode A — Eloquent Search (`FastSearchable`)**: Native-first text matching (`native` default policy, with opt-in `verified` and `fallback` policies), hybrid `FilterPushdown`, integer primary-key binding, and full Eloquent scope/soft-delete/relationship authority.
  - **Mode B — First-Class Laravel Scout Driver (`SCOUT_DRIVER=fastsearch`)**: Drop-in compatibility for existing `Laravel\Scout\Searchable` models (`update`, `delete`, `search`, `paginate`, `map`, `mapIds`, `getTotalCount`, `flush`), typed `scout.fastsearch.index-settings`, and double-sync protection.
  - **Mode C — Direct Index Search (`FastSearch::index(...)`)**: Zero-SQL-query search over `FSS1` v2 stored documents (`SECTION_STORED_DOCS`), typed bitmap/numeric filters, native sorting, relevance ranking, faceted aggregation (`facets()`), and pre-pagination tenant/authorizer enforcement.
- **Configurable Counting Strategies**: `countExact()` (default), `countBounded(int $limit = 1000)`, and `simplePaginate()` (`count_mode = 'none'`) with explicit `countMode()`, `totalIsExact()`, and `hasMore()` metadata on `SearchResult`.
- **Sub-Millisecond Fuzzy & Broad Query Performance**:
  - Pigeonhole trigram pruning + length filtering delivers **`0.048 ms` p50 (`16,291 QPS`)** fuzzy search at 1M records (`461×` speedup).
  - Exact-token short-circuiting and page-sliced hydration deliver **`0.148 ms` p50 (`6,633 QPS`)** on 50K broad substring queries and **`2.341 ms` p50** at 1M records.
- **Scalability, Concurrency & Low Memory Residency**:
  - Verified up to **10,000,000 documents** (`parity_ok: true`, `0.081 ms` exact / `0.159 ms` prefix / `1.197 ms` contains at 10M).
  - Sparse `MappedSegment` blocks keep 1M-record private heap (`RssAnon`) at **`1.52–3.86 MiB`** inside a strict **`256 MiB` cgroup v2** memory cap.
  - 8-worker concurrent reader pool (`32,135 QPS` at 8 readers) and bounded asynchronous `commitAsync()` / `compactAsync()` + `jobStatus()` / `waitForJob()`.
- **Production Tooling**: HTTPS + SHA-256 + Linux ELF64 verified `fastsearch:install`, 13 Artisan commands, and verified compatibility across PHP `8.2`–`8.5`, Laravel `11`–`13`, and Oracle MySQL `8.0.41` & `8.4.4`.

## Known Limitations

- `FS-144`–`FS-145` (multi-segment publication & tiered background compaction to reduce 10M `557 s` commit time) remain open in `M19`.
- `JobRegistry` is in-memory (`MAX_TRACKED_JOBS = 128`); `jobStatus()` returns `JOB_NOT_FOUND` after a daemon restart (committed generations remain persisted in `manifest.json`).
- Remote GitHub Actions 10-combo CI (`FS-092`) and ARM64 release artifact runner execution (`FS-108`) await pushing `main` with owner authorization.
