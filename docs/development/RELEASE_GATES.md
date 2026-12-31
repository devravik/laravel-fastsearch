# Release Gates

A milestone is complete only when its corresponding gate passes with recorded evidence.

| Gate | Milestone | Requirement | Status |
| --- | --- | --- | --- |
| `G00` | `M00` | Repository and toolchains ready (PHP & Blood compile/test cleanly with committed guidelines) | Passed (`clang 20.0.0` + `lld 20.0.0` via Android NDK 29; `blood lint` 0 findings; `LICENSE` mismatch tracked separately in `KNOWN_ISSUES.md`) |
| `G01` | `M01` | Technical feasibility demonstrated (Blood ↔ PHP IPC, reference correctness, stable compilation, competitive benchmark) | Passed (10k-doc parity 100%, `fastsearchd` IPC p50 `0.011 ms` vs SQLite `LIKE` `1.363 ms` = `123.91x`; see `benchmarks/results/m01_latest.json`) |
| `G02` | `M02` | Core search correctness verified (deterministic exact, prefix, and substring search matching reference tests) | Passed (`blood test --engine native --all-reaching`: 15/15 passed) |
| `G03` | `M03` | Persistent storage and recovery verified (survives restart, incremental updates, interrupted-write recovery) | Passed (`manifest.json` atomic gen swap, `gen-1` → `gen-2` compaction cleanup, `mmap_ro` restart persistence, CRC32C bit-flip rejection on every byte, 64-seed decoder fuzz sweep) |
| `G04` | `M04` | Native communication verified (same-machine Unix socket protocol with bounded resources and graceful fallback) | Passed (`0600` Unix socket `fastsearchd`, peer-UID check, bounded request/batch/query limits, PHP `SocketEngine` verified end-to-end) |
| `G05` | `M05` | Functional Laravel alpha (`v0.1.0-alpha`: `Product::fastSearch(...)->where(...)->paginate(20)` on MySQL with fallback) | In Progress (SQLite `:memory:` and `11.8.6-MariaDB` + live `fastsearchd` verified; Oracle MySQL `8.0`/`8.4` run pending) |
| `G06` | `M06` | Supported synchronization paths verified (`v0.2.0-beta`: eventual consistency with retries and failures) | In Progress (outbox migration/observer/worker/InnoDB rollback/sync verified on `11.8.6-MariaDB` + SQLite; Oracle MySQL `8.0`/`8.4` run pending) |
| `G07` | `M07` | Advanced search correctness verified (`v0.3.0-beta`: native filters, ranking, typo tolerance, autocomplete, Scout) | In Progress (`suggest`, `search_fuzzy`, `search_ranked` verified natively and over Unix socket; bitmap/numeric filters & Scout pending) |
| `G08` | `M08` | Security and reliability requirements satisfied (fuzzing, crash recovery, tenant isolation, filesystem & diagnostics safety) | Passed for Alpha (64-seed decoder fuzz, CRC32C bit-flip rejection, path-traversal check, peer-UID, `MSG_NOSIGNAL`, SHA-256 `BinaryVerifier`, non-searchable column isolation verified) |
| `G09` | `M09` | Published reproducible benchmarks (measured against baselines; embedded mode evaluated if beneficial) | Passed (100k 4-way benchmark in `docs/performance.md`: `4,443×` vs `11.8.6-MariaDB LIKE`, `810×` vs SQLite `LIKE`, `2.06×` vs in-process SQLite FTS5 trigram, `2.17 MiB` idle / `32.4–40.7 MiB` cold RSS; `cdylib` mode deferred to Phase 2) |
| `G10` | `M10` | Stable distribution and upgrade process (`v1.0.0`: cross-platform binaries, verified install, docs, CI matrix) | Pending |
