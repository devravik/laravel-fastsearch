# Known Issues & Open Discrepancies

Only verified issues and open discrepancies belong here.

## Open

1. **System-wide `clang` / `lld` absent on default `PATH` (workaround verified)**:
   - `/usr/bin/clang` is not installed, so native Blood commands require exporting `BLOOD_CC` and `PATH` pointing to the existing Android NDK 29 LLVM 20 toolchain (`/home/ravi/Android/Sdk/ndk/29.0.13599879/toolchains/llvm/prebuilt/linux-x86_64/bin`, `clang 20.0.0` + `lld 20.0.0`), or installing system `clang` + `lld`.
2. **Blood `PATH` in non-interactive shells**:
   - `blood 0.0.28` is installed at `/home/ravi/.blood/bin/blood`, which may not be in the default `PATH` for non-interactive agent commands unless `$HOME/.blood/bin` is exported.
3. **Blood lint configuration (`engine/blood-lint.json`)**:
   - `unwired_export` is disabled in `engine/blood-lint.json` for library/test-exercised exports; `empty_catch_swallow` warnings were eliminated via `close_map_quiet()`. `blood lint` now exits `0` (`ok: 0 lint findings`).
4. **Sequential per-request daemon accept loop**:
   - `fastsearchd` (`engine/daemon.blood`) now uses `send_all` (`MSG_NOSIGNAL`) and closes each client connection after serving one request, eliminating idle keep-alive blocking (`FS-033`) and `SIGPIPE` crashes. Heavy long-running `index_batch` or `compact` calls still serialize subsequent requests until completion.
5. **Oracle MySQL `8.0`/`8.4` integration tests & 10-combination CI matrix**:
   - The local database server is `11.8.6-MariaDB-5ubuntu0.1` (verified end-to-end with live `fastsearchd` via `tests/Integration/MySqlIntegrationTest.php`, no hardcoded credentials). A CI job for Oracle MySQL `8.0` and `8.4` has been added to `.github/workflows/ci.yml` and awaits its first remote run.
6. **`M12` streaming indexing throughput & scale validation remaining**:
   - Memory-bounded streaming indexing (`engine/streaming.blood`, `FS-094`–`FS-096`) reduced 100k `VmHWM` from `317.0 MiB` to **`109.0 MiB`** (`128 MiB` budget), **`52.8 MiB`** (`32 MiB`), **`48.0 MiB`** (`16 MiB`), and **`45.6 MiB`** (`8 MiB`, `41` runs, `3` merge passes) with zero leftover `.tmp` files and exact parity.
   - Measured throughput on 100k docs (`35.1–39.0K docs/sec` at `128 MiB` budget) is below the `50K docs/sec` target due to full CRC32C readback + section scan passes per temporary `FSR1` run; optimizing redundant run passes and validating `1M`–`10M` datasets remain open under `M13`.
7. **PHP API exposure gap & benchmark scope (`M11` / `M15` / `M16`)**:
   - `suggest` and `fuzzy` are exposed over daemon IPC and PHP (`EngineInterface` / `SocketEngine`); `search_ranked`, `BitSet`, and `FilterIndex` are currently Blood-only (`M15`).
   - Reported `4,443×` vs `11.8.6-MariaDB LIKE` measures **engine/IPC latency**, not complete Eloquent request latency (SQL verification, filters, pagination counts, hydration). End-to-end comparisons are tracked in `M16`.

## Resolved

- **License mismatch (`FS-091`)**: Resolved — repository retains **Apache-2.0** (`LICENSE` unchanged); `composer.json`, `AGENTS.md`, `PROJECT_PLAN.md`, and `README.md` aligned to `Apache-2.0`.
