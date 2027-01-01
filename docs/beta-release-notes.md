# Laravel FastSearch `v0.3.0-beta` Release Notes

> **Beta Release Notice**: `v0.3.0-beta` is a public beta release targeting single-host Laravel 11, 12, and 13 deployments on Linux (`x86_64` and `aarch64`).

## Highlights

- **Three Unified Search Modes** powered by the Blood `0.0.28` native engine:
  - **Mode A — Eloquent Search (`FastSearchable`)**: Native-first text matching (`native` default policy, with opt-in `verified` and `fallback` policies), hybrid filter pushdown, integer primary-key binding, and full Eloquent scope, soft-delete, and relationship authority.
  - **Mode B — First-Class Laravel Scout Driver (`SCOUT_DRIVER=fastsearch`)**: Drop-in compatibility for existing `Laravel\Scout\Searchable` models (`update`, `delete`, `search`, `paginate`, `map`, `mapIds`, `getTotalCount`, `flush`), typed `scout.fastsearch.index-settings`, and double-sync protection.
  - **Mode C — Direct Index Search (`FastSearch::index(...)`)**: Zero-SQL-query search over `FSS1` v2 stored documents, typed bitmap/numeric filters, native sorting, relevance ranking, faceted aggregation (`facets()`), and pre-pagination tenant/authorizer enforcement.
- **Production Synchronization & Reliability**:
  - Preserves `FSS1` v2 metadata (`filters`, `sorts`, `stored`, `facets`) across deletes, incremental commits, compaction, and daemon restarts.
  - Shared synchronization coordinator (`SyncCoordinator`) with durable outbox batching/coalescing, connection-aware `afterCommit()` transaction safety, optional MySQL bulk-write triggers (`fastsearch:watch` / `fastsearch:unwatch`), and index reconciliation (`fastsearch:reconcile`).
  - Separated connection, search, write, maintenance, and job-poll timeouts with confirmed async publication (`commitAsync` / `compactAsync` / `waitForJob`).
  - Mandatory native tenant filtering (`tenant_column`, `require_tenant`) for Scout and Direct Search.
- **Configurable Counting Strategies**: `countExact()` (default), `countBounded(int $limit = 1000)`, and `simplePaginate()` (`count_mode = 'none'`) with explicit `countMode()`, `totalIsExact()`, and `hasMore()` metadata on `SearchResult`.
- **Sub-Millisecond Fuzzy & Broad Query Performance**:
  - Pigeonhole trigram pruning + length filtering delivers **`0.048 ms` p50 (`16,291 QPS`)** fuzzy search at 1M records (`461×` speedup).
  - Exact-token short-circuiting and page-sliced hydration deliver **`0.148 ms` p50 (`6,633 QPS`)** on 50K broad substring queries and **`2.341 ms` p50** at 1M records.
- **Scalability, Concurrency & Low Memory Residency**:
  - Verified up to **10,000,000 documents** (`parity_ok: true`, `0.081 ms` exact / `0.159 ms` prefix / `1.197 ms` contains at 10M).
  - Sparse `MappedSegment` blocks keep 1M-record private heap (`RssAnon`) at **`1.52–3.86 MiB`** inside a strict **`256 MiB` cgroup v2** memory cap.
  - 8-worker concurrent reader pool (`32,135 QPS` at 8 readers) and verified 1M-record sustained mixed read/write (`2.101 ms` p50, `0` reader errors across `78,326` queries).
- **Developer Experience & Production Tooling**:
  - Scout-first `fastsearch:install` and `fastsearch:doctor` (`--json`, `PASS`/`WARN`/`FAIL`, exit codes) with HTTPS + SHA-256 + Linux ELF64 verification, 16 Artisan commands, and verified compatibility across PHP `8.2`–`8.5`, Laravel `11`–`13`, and MySQL `8.0` & `8.4`.

## Known Limitations

- **Single-host topology**: Multi-server shared-index topologies (NFS/EFS or distributed replication) are not supported in `v0.3.0-beta`; see [deployment-topology.md](deployment-topology.md).
- **Full-segment compaction & 10M commit time**: Multi-segment searchable publication and tiered background compaction are planned for a future release to reduce write amplification during large commits.
- **Short fuzzy queries**: Fuzzy queries shorter than `6` bytes (`d=1`) or `9` bytes (`d=2`) fall back to a length-filtered dictionary scan.
- **In-memory async job table**: `JobRegistry` tracks up to `128` async jobs in memory; `jobStatus()` returns `JOB_NOT_FOUND` after a daemon restart (committed generations remain persisted in `manifest.json`).
- **Synchronous Scout post-commit caveat**: In synchronous Scout mode (`scout_durable_sync = false`), `afterCommit()` prevents indexing rolled-back transactions, but if `fastsearchd` fails after SQL has committed, durable retry requires `scout_durable_sync = true` or `fastsearch:reconcile`.
