# Known Issues and Limitations

Only verified open items, architectural boundaries, environment notes, and evidenced resolutions belong here.

## Release Verification Pending

- **`FS-092`: Remote PHP/Laravel compatibility matrix & Oracle MySQL CI**:
  - Local Docker `mysql:8.4.4` (`79/79` PHPUnit tests, `607` assertions, `0` skips) and `mysql:8.0.41` (`MySqlIntegrationTest`) are verified, and the 10-combo PHP/Laravel matrix + Blood job passed in GitHub Actions (`53151344177`). Re-running remote CI after the `ProductionSyncAndV2Test` MySQL credential env fix is pending.
- **`FS-108`: ARM64 build and execution**:
  - `build-linux-aarch64` (`ubuntu-24.04-arm`) is configured in `.github/workflows/release.yml` and awaits remote GitHub Actions execution and artifact verification.

## Open Performance Optimizations

- **`FS-131`: End-to-end indexing and commit throughput**:
  - Memory-bounded streaming indexing (`engine/streaming.blood`) is verified up to **10M records** (`FS-130`, `3.42 GiB` segment, `parity_ok: true`) and inside a **`256 MiB` cgroup v2** cap at 1M records (`FS-129`, `1.52–3.86 MiB` `RssAnon`).
  - End-to-end indexing + commit throughput (`30.3K docs/s` at 100K, `22.3K docs/s` at 1M, `14.6K docs/s` on 1M v2 mixed benchmark, `13.6K docs/s` at 10M, `13.8K docs/s` on 1M v2 stored+filtered+sorted) remains below the `50K docs/s` target because `commit()` performs `.fsr` run flushing, k-way `merge_run_group`, and full CRC32C verification passes (`indexBatch` alone is `55.7K–71.6K docs/s`).
- **`FS-149`: Large-scale (`10M`) re-benchmark** — Pending re-run after M23/M24 multi-segment + tiered compaction and `beta.16` optimizations to measure against the `736.4 s` baseline (`benchmarks/results/fs130_10m.json`).
- **Short fuzzy-query dictionary scanning**:
  - Following pigeonhole trigram pruning (`mmap_fuzzy_pigeonhole_candidates` in `engine/mapped.blood`), longer fuzzy queries (`len >= 6` for `d=1`, `len >= 9` for `d=2`) run at `0.043–0.057 ms` p50 at 100K–1M docs (`21,417 QPS` at 100K in `benchmarks/results/m18_competitors.json`).
  - Short fuzzy queries (`len < 6` for `d=1`, `len < 9` for `d=2`) still scan the term dictionary, now guarded by raw-byte ASCII pre-filtering (`ascii_fuzzy_bytes_may_match`, cutting 1M `fuzzy_short_ipho` from `16.471 ms` to `10.937 ms`).
- **High-frequency `m25_diagnose.php` `VmRSS` vs `Pss` on `tmpfs`**:
  - Per-worker `CachedMap` (`std.ReadMap` is `linear`, non-`Shareable` in Blood `0.0.28`) maps segments separately per active worker thread, so `smaps_rollup` `Rss` can sum duplicate VMAs (`665.68 MB` `Rss` vs `214.39 MB` `Pss` across 260K docs after searches on `tmpfs`). Physical RAM remains ~1× the index size (`Pss`).
- **Compaction wall time at `1M` docs**:
  - In `benchmarks/results/m21_mixed_rw.json` (`1M` docs, 4 concurrent readers during writes + full compaction), `compact_sec` is `114.602 s` while keeping `reader_errors: 0` and `reader_p99_ms: 12.069 ms` (`52,941` queries). Incremental batches commit in `50.523 ms` p50 (`50.782 ms` visibility lag, limited by `50 ms` `job_poll_ms`).

## Supported Architectural Limitations

- **Single-host deployment (`v0.3.0-beta`)**: Multi-server shared-index topologies (NFS/EFS or distributed replication) are not supported; see `docs/deployment-topology.md`.
- **Local Unix domain socket communication**: `fastsearchd` binds a `0600` peer-UID-verified local Unix socket (`ADR-002`).
- **Bounded concurrent readers & serialized writer**: `fastsearchd` (`engine/daemon.blood`) serves reads concurrently across `MAX_READ_WORKERS = 8` (`32,135 QPS` at 8 readers, `FS-132`), while writes/commits/compactions serialize on a single writer worker (`MAX_WRITE_QUEUE = 32`).
- **Asynchronous synchronization consistency & synchronous Scout post-commit caveat**:
  - `ModelObserver` and `fastsearch.sync.scout_durable_sync = true` record mutations into `fastsearch_changes` inside the model's SQL transaction for durable retry via `SyncWorker`.
  - In synchronous Scout direct mode (`scout_durable_sync = false`), `FastSearchScoutEngine` defers mutations via `$model->getConnection()->afterCommit(...)` so rolled-back transactions do not mutate the native index; however, if the native engine fails *after* SQL has already committed, SQL remains committed and durable retry requires `scout_durable_sync = true` or `fastsearch:reconcile`.
- **Bounded in-memory asynchronous job tracking**: `fastsearchd` tracks up to `MAX_TRACKED_JOBS = 128` async `commit`/`compact` jobs in memory (not persisted across daemon restarts).
- **Intentional Blood lint configuration**: `unwired_export` is disabled in `engine/blood-lint.json` for library/test-exercised exports; `blood lint` exits `0` (`0` findings).

## Development Environment Notes

- **Pinned Blood compiler (`0.0.28`)**: Installed at `/home/ravi/.blood/bin/blood`. Minimal non-interactive shells must include `$HOME/.blood/bin` in `PATH`.
- **System-wide `clang` / `lld` absent on default `PATH`**: `/usr/bin/clang` and `/usr/bin/lld` are not installed on this host. Native Blood builds/tests use the Android NDK 29 LLVM 20 toolchain via:
  - `PATH="/home/ravi/.blood/bin:/home/ravi/Android/Sdk/ndk/29.0.13599879/toolchains/llvm/prebuilt/linux-x86_64/bin:$PATH"`
  - `BLOOD_CC="/home/ravi/Android/Sdk/ndk/29.0.13599879/toolchains/llvm/prebuilt/linux-x86_64/bin/clang"`

## Resolved Issues

- **License mismatch (`FS-091`)**: Aligned `composer.json`, `AGENTS.md`, `PROJECT_PLAN.md`, and `README.md` to `Apache-2.0` (`LICENSE` unchanged).
- **`FSS1` v2 metadata preservation (`FS-168`)**: `compact_manifest_v2` and `export_live_docs` preserve `filters`, `sorts`, `stored`, and `facets` across deletes, incremental commits, compaction, and restarts (`ProductionSyncAndV2Test`).
- **Transaction rollback & multi-connection synchronization (`FS-174`)**: `FastSearchScoutEngine` uses `$model->getConnection()->afterCommit(...)` for non-default connections and nested transactions, and `SyncWorker` retries safely after post-commit daemon outages (`ProductionSyncAndV2Test`).
- **Numeric primary-key reconciliation (`FS-177`)**: `IndexReconciler` casts `array_keys()` to strings so numeric IDs are accepted by `deleteBatch()` (`ProductionSyncAndV2Test`).
- **Oracle MySQL `8.0` and `8.4` local verification (`FS-150`, `M21`)**: `MySqlIntegrationTest` (`23` assertions) verified on Docker `mysql:8.0.41` and `mysql:8.4.4`; full `79/79` PHPUnit suite (`607` assertions, `0` skips) + `29/29` Blood native tests (`108` total passing tests) verified with Docker `mysql:8.4.4`.
- **Large-scale fuzzy-query performance**: Pigeonhole trigram pruning (`mmap_fuzzy_pigeonhole_candidates`) cut 1M `fuzzy_typo` p50 from `22.161 ms` to `0.048–0.057 ms` (`17,254 QPS`); `beta.16` also eliminated O(N²) `posting_insert` and random-access doc scanning on the dictionary-scan path (`m25_diagnose.php` 260K `fuzzy_d1`: `54.294 ms` → `7.620–7.962 ms`).
- **Broad substring verification, dense filter bitsets & multi-segment publication (`FS-144`, `FS-145`, `beta.16`)**: Searchable multi-segment publication and independent tiered background compaction shipped in M23/M24. In `beta.16`, sequential `doc_blocks` cursor verification (`mmap_verify_candidates_contains`) + term-dictionary substring matching (`mmap_term_dict_substring_docs`) cut 260K multi-segment `substring_idget` (`259,980` exact hits) from `203.327 ms` to `6.738 ms` (**30.1× faster**); lock-free `Shared<MappedSegment>` reads cut 100K 8-reader `p99` from `0.312 ms` to `0.103 ms` (`30,043.4 QPS`, `benchmarks/results/fs132_readers.json`); and smallest-span `And` filter ordering + streaming varint intersection + bounded dense `u64` filter bitsets (`4 MiB` cap/segment) cut 1M `cat10_and_active` from `3.335 ms` to `0.427 ms` (**7.8×**), `faceted_search` from `7.158 ms` to `2.666 ms` (**2.7×**, vs `9.244 ms` in `fs148`), and `filtered_sorted_paginated` from `4.291 ms` to `2.956 ms` (vs `9.562 ms` in `fs148`).
- **`m21_mixed_rw.php` observability**: Now records `per_batch_pub_p50_ms` (`50.523 ms`), `visibility_lag_p50_ms` (`50.782 ms`), `index_bytes_after_build` (`427.0 MB`), `index_bytes_after_compact` (`424.4 MB`), and `index_bytes_written_delta` (`428.6 MB`) at `1M` docs with `52,941` concurrent reader queries, `0` errors, and `p99: 12.069 ms` (down from `20.769 ms`).
- **Ten-million-record scalability (`FS-130`)**: Completed 10M `m13_scale.php` run (`3.42 GiB` segment, `parity_ok: true`, `benchmarks/results/fs130_10m.json`).
