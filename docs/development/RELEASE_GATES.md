# Release Gates

A milestone is complete only when its corresponding gate passes with recorded evidence.

| Gate | Milestone | Requirement | Status |
| --- | --- | --- | --- |
| `G00` | `M00` | Repository and toolchains ready (PHP & Blood compile/test cleanly with committed guidelines) | Passed (`clang 20.0.0` + `lld 20.0.0` via Android NDK 29; `blood lint` 0 findings; `Apache-2.0` aligned via `FS-091`) |
| `G01` | `M01` | Technical feasibility demonstrated (Blood ↔ PHP IPC, reference correctness, stable compilation, competitive benchmark) | Passed (10k-doc parity 100%, `fastsearchd` IPC p50 `0.011 ms` vs SQLite `LIKE` `1.363 ms` = `123.91×`; see `benchmarks/results/m01_latest.json`) |
| `G02` | `M02` | Core search correctness verified (deterministic exact, prefix, and substring search matching reference tests) | Passed (`blood test --engine native --all-reaching`: **18/18** passed) |
| `G03` | `M03` | Persistent storage and recovery verified (survives restart, incremental updates, interrupted-write recovery) | Passed (`manifest.json` atomic gen swap, `gen-1` → `gen-2` compaction cleanup, `mmap_ro` restart persistence, CRC32C bit-flip rejection on every byte, 64-seed decoder fuzz sweep) |
| `G04` | `M04` | Native communication verified (same-machine Unix socket protocol with bounded resources and graceful fallback) | Passed (`0600` Unix socket `fastsearchd`, peer-UID check, `MSG_NOSIGNAL`, per-request connections, bounded limits, PHP `SocketEngine` verified end-to-end) |
| `G05` | `M05` | Functional Laravel alpha (`v0.1.0-alpha`: `Product::fastSearch(...)->where(...)->paginate(20)` on MySQL with fallback) | In Progress (SQLite `:memory:` and `11.8.6-MariaDB` + live `fastsearchd` verified; Oracle MySQL `8.0`/`8.4` remote CI run pending `FS-092`) |
| `G06` | `M06` | Supported synchronization paths verified (`v0.2.0-beta`: eventual consistency with retries and failures) | In Progress (outbox migration/observer/worker/InnoDB rollback/sync verified on `11.8.6-MariaDB` + SQLite; Oracle MySQL `8.0`/`8.4` remote CI & stress tests pending `FS-092`/`FS-111`) |
| `G07` | `M07` | Advanced search correctness verified (`v0.3.0-beta`: native filters, ranking, typo tolerance, autocomplete, Scout) | In Progress (`suggest`/`fuzzy` exposed in daemon + PHP; `search_ranked`, `BitSet`, `FilterIndex` are Blood-only so far; `M15` tracks completion) |
| `G08` | `M08` | Security and reliability requirements satisfied (fuzzing, crash recovery, tenant isolation, filesystem & diagnostics safety) | Passed for Alpha (64-seed decoder fuzz, CRC32C bit-flip rejection, path-traversal check, peer-UID, `MSG_NOSIGNAL`, SHA-256 `BinaryVerifier`, non-searchable column isolation verified) |
| `G09` | `M09` | Published reproducible benchmarks (measured against baselines; embedded mode evaluated if beneficial) | Passed for 100K Native/IPC Scope (100k 4-way benchmark in `docs/performance.md`: `4,443×` vs `11.8.6-MariaDB LIKE`, `810×` vs SQLite `LIKE`, `2.06×` vs in-process SQLite FTS5 trigram; full Eloquent app-level comparisons tracked in `M16`) |
| `G10` | `M10` | Stable distribution and upgrade process (`v1.0.0`: cross-platform binaries, verified install, docs, CI matrix) | Pending (`M17` remote installer, ARM64, L11–13 fresh installs, release publishing) |
| `G11` | `M11` | Alpha release blockers closed (license aligned, remote CI green incl. Oracle MySQL `8.0`/`8.4`, docs audited) | In Progress (`FS-091` Apache-2.0 & `FS-093` audit done; `FS-092` awaiting remote CI execution) |
| `G12` | `M12` | Memory-bounded streaming indexing (internal budget `128 MiB` configurable, 1M/10M parity, temp cleanup, crash recovery) | In Progress (`FS-094`–`FS-096` verified at `100k`: `27/27` native tests, `109.0 MiB` `VmHWM` at `128 MiB` budget / `45.6 MiB` at `8 MiB`; `1M`–`10M` & `50K/sec` tuning remain) |
| `G13` | `M13` | Million-record scalability verified (100K/1M/5M/10M datasets, constrained VPS 512 MB–4 GB) | Pending |
| `G14` | `M14` | Non-blocking concurrent search during indexing/compaction/rebuild with bounded tail latency | Pending |
| `G15` | `M15` | First-class Scout driver, Direct Search, persisted native bitmap/numeric filters, stored docs, native sorting/pagination, configurable SQL policies (`native`/`verified`/`fallback`), and direct-search authorization | Pending |
| `G16` | `M16` | Reproducible end-to-end Eloquent benchmarks vs FULLTEXT, Scout, FTS5, Meilisearch, Typesense | Pending |
| `G17` | `M17` | Production deployment & public beta (remote verified installer, ARM64, fresh L11–13 installs, extended reliability) | Pending |
