# Known Issues and Limitations

Only verified open items, architectural boundaries, environment notes, and evidenced resolutions belong here.

## Supported Architectural Limitations & RC.1 Boundaries

- **Single-host deployment (`v0.3.0-rc.1`)**: Multi-server shared-index topologies (NFS/EFS or distributed replication) are not supported; see `docs/deployment-topology.md`.
- **Unfiltered fuzzy search (`v0.3.0-rc.1`)**: `DirectSearchBuilder` (`search(..., 'fuzzy')` / `fuzzy()`) and `FastSearchScoutEngine` reject fuzzy queries when `where()`, `forTenant()`, `orderBy()`, or `facets()` constraints are present (`FastSearchException`) rather than silently ignoring authorization filters; fuzzy candidate retrieval is capped at `50,000`. Filtered fuzzy search is planned for `v0.4.0`.
- **Direct-only native facets (`v0.3.0-rc.1`)**: `DirectSearchBuilder::facets()` and `SocketEngine::search()` support native facet aggregation across segments (`NativeDaemonTest`, `MultiSegmentCorrectnessTest`, `ProductionSyncAndV2Test`); Scout `Builder` facet integration is planned for `v0.4.0`.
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
- **Remote CI matrix & ARM64 release builds (`FS-092`, `FS-108`)**: Verified on GitHub Actions (`v0.3.0-rc.1`: 3-combo PR / 10-combo main+tag PHP `8.2`–`8.5` × Laravel `11`–`13`, Blood `0.0.28`, Oracle MySQL `8.0` & `8.4`, and Linux `x86-64` + `ARM64` release asset publishing).
- **Ten-million-record scalability (`FS-130`)**: Completed 10M `m13_scale.php` run (`3.42 GiB` segment, `parity_ok: true`, `benchmarks/results/fs130_10m.json`).
