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
  - End-to-end indexing + commit throughput (`30.3K docs/s` at 100K, `22.3K docs/s` at 1M, `14.6K docs/s` on 1M v2 mixed benchmark, `13.6K docs/s` at 10M) remains below the `50K docs/s` target because `commit()` performs `.fsr` run flushing, k-way `merge_run_group`, and full CRC32C verification passes (`indexBatch` alone is `55.7K–71.6K docs/s`).
- **`FS-144`: Searchable multi-segment publication** — Pending implementation and benchmark evidence (`M19`).
- **`FS-145`: Tiered background compaction** — Pending implementation and benchmark evidence (`M19`).
- **`FS-149`: Large-scale (`10M`) re-benchmark** — Pending completion of `FS-144` / `FS-145` to measure against the `736.4 s` baseline (`benchmarks/results/fs130_10m.json`).
- **Short fuzzy-query dictionary scanning**:
  - Following pigeonhole trigram pruning (`mmap_fuzzy_pigeonhole_candidates` in `engine/mapped.blood`), longer fuzzy queries (`len >= 6` for `d=1`, `len >= 9` for `d=2`) run at `0.048 ms` p50 (`16,291.3 QPS`) at 1M docs.
  - Short fuzzy queries (`len < 6` for `d=1`, `len < 9` for `d=2`) still fall back to the length-filtered dictionary scan.
- **Benchmark scope**:
  - `benchmarks/scenarios/m21_mixed_rw.php` verifies 1M-record sustained mixed read/write (`14,601.9 docs/s` initial, `8,000` upserts, `2,000` deletes, `78,326` concurrent reader queries, `0` errors, `2.101 ms` p50, `11.688 ms` p95, `20.769 ms` p99), while database-to-index visibility lag, total bytes written, and per-batch publication duration are not yet recorded in that script.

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
- **Large-scale fuzzy-query performance**: Pigeonhole trigram pruning (`mmap_fuzzy_pigeonhole_candidates`) cut 1M `fuzzy_typo` p50 from `22.161 ms` to `0.048 ms` (`16,291.3 QPS`).
- **Ten-million-record scalability (`FS-130`)**: Completed 10M `m13_scale.php` run (`3.42 GiB` segment, `parity_ok: true`, `benchmarks/results/fs130_10m.json`).
