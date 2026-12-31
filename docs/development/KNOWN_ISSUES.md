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
4. **Native `blood lint` warnings**:
   - `blood lint` reports 5 `unwired_export` warnings (library helpers not called from `main.blood`) and 14 `empty_catch_swallow` warnings in `load_segment_mmap`/`verify_segment_mmap` where closing the mapped view during error unwinding intentionally ignores secondary `close()` errno values.
5. **Single-threaded sequential daemon accept loop & in-memory `index_batch`**:
   - `fastsearchd` (`engine/daemon.blood`) currently handles one client connection at a time sequentially and holds active `SearchIndex` state in memory until `commit` writes the atomic `FSS1` segment (loaded via `mmap_ro` on restart). Concurrent multi-client handling and multi-segment manifests remain future work (`FS-033`, `M03`).
6. **MySQL `8.0`/`8.4` integration tests & 18-combination CI matrix**:
   - Laravel feature tests currently execute on `PHP 8.5.4` + `laravel/framework v13.50.0` + SQLite `:memory:`. Real MySQL `8.0`/`8.4` tests and the full matrix remain pending.
