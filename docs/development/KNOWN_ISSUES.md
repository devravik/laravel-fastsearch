# Known Issues & Open Discrepancies

Only verified issues and open discrepancies belong here.

## Open

1. **System-wide `clang` / `lld` absent on default `PATH` (workaround verified)**:
   - `/usr/bin/clang` is not installed, so native Blood commands require exporting `BLOOD_CC` and `PATH` pointing to the existing Android NDK 29 LLVM 20 toolchain (`/home/ravi/Android/Sdk/ndk/29.0.13599879/toolchains/llvm/prebuilt/linux-x86_64/bin`, `clang 20.0.0` + `lld 20.0.0`), or installing system `clang` + `lld`.
2. **Blood `PATH` in non-interactive shells**:
   - `blood 0.0.28` is installed at `/home/ravi/.blood/bin/blood`, which may not be in the default `PATH` for non-interactive agent commands unless `$HOME/.blood/bin` is exported.
3. **Blood lint configuration (`engine/blood-lint.json`)**:
   - `unwired_export` is disabled in `engine/blood-lint.json` for library/test-exercised exports; `empty_catch_swallow` warnings were eliminated via `close_map_quiet()`. `blood lint` now exits `0` (`ok: 0 lint findings`).
4. **Concurrent reader scaling & writer serialization**:
   - `fastsearchd` (`engine/daemon.blood`) uses `std.tasks.PoolTasks` (`MAX_READ_WORKERS = 8`) with immutable per-index `Shared<Mutex<MappedSegment>>` snapshots and a dedicated bounded writer channel (`write_ch = 32`). Write/commit/compact operations still execute sequentially on the writer worker, while concurrent reads scale across 8 workers (`32,135 QPS` at 8 readers, `FS-132`).
5. **Oracle MySQL `8.0`/`8.4` integration tests & 10-combination CI matrix**:
   - Local `MySqlIntegrationTest` (`23` assertions) is verified against Docker `mysql:8.4.4` (`benchmarks/docker/docker-compose.competitors.yml`) and `11.8.6-MariaDB`. Remote GitHub Actions CI execution for the full 10-combo PHP/Laravel matrix (`FS-092`) and Oracle MySQL `8.0` awaits remote runner execution.
6. **`M12`/`M13.1` streaming indexing throughput (`FS-131`)**:
   - Memory-bounded streaming indexing (`engine/streaming.blood`) verified up to **10M records** (`FS-130`, `3.42 GiB` segment, `parity_ok: true`) and inside a **`256 MiB` cgroup v2** cap at 1M records (`FS-129`, `1.52–3.86 MiB` `RssAnon`).
   - End-to-end indexing+commit throughput (`30.3K docs/s` at 100K, `22.3K docs/s` at 1M, `13.6K docs/s` at 10M) remains below the `50K docs/sec` target because `commit()` performs `.fsr` run flushing + k-way `merge_run_group` + full CRC32C verification passes (`indexBatch` alone is `55.7K–71.6K docs/s`).
7. **Benchmark scope & competitor baselines (`M16` / `M18` / `M19`)**:
   - End-to-end Laravel/Eloquent, Scout, Direct Search, MySQL `8.4.4` (`LIKE` & `FULLTEXT`), Meilisearch `v1.12.8`, and Typesense `27.1` benchmarks are recorded in `docs/benchmarks-m16.md`, `docs/benchmarks-m18.md`, and `docs/benchmarks-m19.md`. Following pigeonhole trigram pruning (`e67c37e`), FastSearch `fuzzy_typo` improved from `22.161 ms` to **`0.048 ms` p50 (`16,291.3 QPS`)** at 1M docs. Short fuzzy queries (`len < 6` for `d=1`, `len < 9` for `d=2`) still use the length-filtered dictionary scan.

## Resolved

- **License mismatch (`FS-091`)**: Resolved — repository retains **Apache-2.0** (`LICENSE` unchanged); `composer.json`, `AGENTS.md`, `PROJECT_PLAN.md`, and `README.md` aligned to `Apache-2.0`.
