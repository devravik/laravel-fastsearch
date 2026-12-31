# Known Issues & Open Discrepancies

Only verified issues and open discrepancies belong here.

## Open

1. **Missing Clang 16+ for native Blood compilation (`FS-003.5` / `G00`)**:
   - `blood 0.0.28` requires Clang 16+ (`clang` / `lld`, or `BLOOD_CC=/path/to/clang`) to emit and link native binaries.
   - `blood check`, `blood lint`, and `blood test --engine vm` pass, whereas native `blood test` fails at link with `could not start clang`.
2. **License file mismatch (`LICENSE` vs `AGENTS.md` / `PROJECT_PLAN.md` / `composer.json`)**:
   - The repository's initial commit (`6f90033`) created `LICENSE` as **Apache License 2.0**, whereas `AGENTS.md`, `PROJECT_PLAN.md`, `FS-001.6`, and `composer.json` state **MIT**.
   - `LICENSE` has been left untouched pending explicit repository owner confirmation on whether to replace `LICENSE` with MIT or update `composer.json` and `AGENTS.md` to `Apache-2.0`.
3. **Blood `PATH` in non-interactive shells**:
   - `blood 0.0.28` is installed at `/home/ravi/.blood/bin/blood`, which may not be in the default `PATH` for non-interactive agent commands unless `$HOME/.blood/bin` is exported.
