# Known Issues & Open Discrepancies

Only verified issues and open discrepancies belong here.

## Open

1. **System-wide `clang` / `lld` absent on default `PATH` (workaround verified)**:
   - `/usr/bin/clang` is not installed, so native Blood commands require exporting `BLOOD_CC` and `PATH` pointing to the existing Android NDK 29 LLVM 20 toolchain (`/home/ravi/Android/Sdk/ndk/29.0.13599879/toolchains/llvm/prebuilt/linux-x86_64/bin`, `clang 20.0.0` + `lld 20.0.0`), or installing system `clang` + `lld`.
2. **License file mismatch (`LICENSE` vs `AGENTS.md` / `PROJECT_PLAN.md` / `composer.json`)**:
   - The repository's initial commit (`6f90033`) created `LICENSE` as **Apache License 2.0**, whereas `AGENTS.md`, `PROJECT_PLAN.md`, `FS-001.6`, and `composer.json` state **MIT**.
   - `LICENSE` has been left untouched pending explicit repository owner confirmation on whether to replace `LICENSE` with MIT or update `composer.json` and `AGENTS.md` to `Apache-2.0`.
3. **Blood `PATH` in non-interactive shells**:
   - `blood 0.0.28` is installed at `/home/ravi/.blood/bin/blood`, which may not be in the default `PATH` for non-interactive agent commands unless `$HOME/.blood/bin` is exported.
4. **Blood lint configuration (`engine/blood-lint.json`)**:
   - `unwired_export` is disabled in `engine/blood-lint.json` for library/test-exercised exports; `empty_catch_swallow` warnings were eliminated via `close_map_quiet()`. `blood lint` now exits `0` (`ok: 0 lint findings`).
5. **Single-threaded sequential daemon accept loop & idle keep-alive blocking (`FS-033`)**:
   - `fastsearchd` (`engine/daemon.blood`) enforces peer-UID verification, bounded resource limits, atomic `manifest.json` generation swaps, and `mmap_ro` reload on restart, but serves one client connection at a time sequentially. A client holding an idle keep-alive socket open blocks queued connections in the listen backlog until it disconnects.
6. **Oracle MySQL `8.0`/`8.4` integration tests & 10-combination CI matrix**:
   - The local database server is `11.8.6-MariaDB-5ubuntu0.1` (verified end-to-end with live `fastsearchd` via `tests/Integration/MySqlIntegrationTest.php`, no hardcoded credentials). A CI job for Oracle MySQL `8.0` and `8.4` has been added to `.github/workflows/ci.yml` and awaits its first remote run.
7. **Observed 25k-doc RSS (`M09`)**:
   - After fixing the O(N²) posting-list clone in `engine/index.blood`, 25k-doc indexing rose from `2,959.3` → **`72,710.5 docs/sec`** (`343.83 ms`), while `VmRSS` dropped modestly (`85,344` → `82,260 kB`) because active `SearchIndex` state remains in memory until compaction/restart. Streaming multi-segment commits remain future `M09` work.
