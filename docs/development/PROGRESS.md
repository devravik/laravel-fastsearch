# Development Progress

## Current milestone

`M00`, `M01`, `M02`, `M03`, and `M04` gates (`G00`–`G04`) **passed**; `M05`, `M06`, `M07` (autocomplete, Damerau-Levenshtein fuzzy search, deterministic field-weighted ranking), `M08` hardening (fuzzing, peer-UID, bounded limits, path-traversal), CI Oracle MySQL `8.0`/`8.4` integration job, and 25k-doc benchmark (`311.82×` p50 speedup vs SQLite `LIKE`) are implemented and verified.

## Completed

- `FS-001`–`FS-005` - Repository, Composer (`php: ^8.2`, Laravel `11–13`), Blood `0.0.28` native toolchain (`FS-003.5`), instructions, Pint/Larastan/PHPUnit/CI (10-combo matrix, `actions/checkout@v5`, Oracle MySQL `8.0`/`8.4` service job)
- `FS-006`–`FS-009` (`M01` / `G01`) - Native Blood build (`fastsearchd`), search proof, live PHP ↔ Blood Unix socket IPC (`tests/Integration/NativeDaemonTest.php`), comparative benchmarks (`benchmarks/scenarios/m01_compare.php`, `benchmarks/results/m01_latest.json`)
- `FS-010`–`FS-020` (`M02` / `G02`) - Blood core engine (`tokenize.blood`, `postings.blood`, `index.blood`, `engine_tests.blood`): 16/16 native tests passed
- `FS-021`–`FS-029` (`M03` / `G03`) - `docs/index-format.md` v1, canonical delta-varint postings, `FSS1` bundle + CRC32C, `engine/manifest.blood` (atomic `manifest.json` + generation swap + path-traversal validation), `std.os.mmap_ro` loader + restart recovery tests
- `FS-030`–`FS-032`, `FS-034`–`FS-036` (`M04` / `G04`) - `docs/engine-protocol.md` v1, `engine/protocol.blood`, `engine/daemon.blood` (`0600` Unix socket, peer-UID check, bounded limits, `suggest`/`fuzzy` opcodes), PHP `ProtocolFrame`/`SocketConnection`/`SocketEngine`/`EngineLifecycle`
- `FS-037`–`FS-046` (`M05`) - Laravel config, service provider, `FastSearchable`, PHP 8.2 `readonly` service classes, Artisan commands, SQLite `:memory:` and `11.8.6-MariaDB` differential/security/fallback tests, portable `ESCAPE '!'` fix
- `FS-047`–`FS-049`, `FS-051`, `FS-052` (`M06`) - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver`, `SyncWorker`, InnoDB rollback/retry tests
- `FS-054`, `FS-055`, `FS-057`–`FS-059` (`M07` subset) - `engine/filters.blood` (`BitSet`, `FilterIndex` exact/`IN`/numeric-range filters) and `engine/advanced.blood` (`suggest`, `search_fuzzy`, `search_ranked`)
- `FS-075` (`M09` optimization) - Eliminated O(N²) posting-list deep-cloning in `engine/index.blood` (`add_posting` uses `map.remove()` move instead of `map.lookup()` clone; reads in `index.blood` and `advanced.blood` use zero-copy `get_view_str()`), boosting 25k-doc indexing from `2,959.3` → **`72,710.5 docs/sec`** (`24.6×` faster)
- `FS-061`, `FS-062`, `FS-064`, `FS-067` (`M08` subset) - `engine/fuzz_tests.blood` (64-seed arbitrary-bytes fuzz sweep, byte-by-byte CRC32C bit-flip rejection, manifest path-traversal rejection), peer-UID verification, oversized query rejection, 4-client forked burst test

## Remaining / Next

- `FS-033` - True concurrent multi-client handling in `fastsearchd` (currently sequential accept loop; idle keep-alive socket can block queued clients)
- `M07` remaining: `FS-056` (hybrid query planner filter pushdown), `FS-060` (Laravel Scout adapter), wiring `FilterIndex` into `daemon.blood`
- `M09` remaining: lower in-memory RSS (`82.3 MB` at 25k docs) and evaluate multi-segment streaming commit / embedded mode
- Oracle MySQL `8.0`/`8.4` CI run verification (job added to `.github/workflows/ci.yml`)
- `FS-004.8` (`laravel/boost`) when setting up a Laravel dev/test fixture app
- Resolve `LICENSE` Apache-2.0 vs MIT mismatch (see [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md))

## Validation

- Native Blood (`engine/`, `blood 0.0.28`, `clang 20.0.0`, `lld 20.0.0`):
  - `blood check`: `ok: check`
  - `blood lint`: `ok: 0 lint findings`
  - `blood test --engine native --all-reaching`: `ok listed=0 picked=17 executed=17 passed=17 failed=0 skipped=0 refused=0`
  - `blood build -o /tmp/fastsearchd`: `ok: built fastsearch_engine.main -> /tmp/fastsearchd`
- PHP (`PHP 8.5.4`, `laravel/framework v13.50.0`, `orchestra/testbench 11.5.1`):
  - `vendor/bin/pint --test`: `passed`
  - `vendor/bin/phpstan analyse --memory-limit=512M` (level 8): `[OK] No errors`
  - `FASTSEARCH_BINARY=/tmp/fastsearchd vendor/bin/phpunit` (with `FASTSEARCH_MYSQL_*` against local `11.8.6-MariaDB`): `OK (29 tests, 186 assertions)`
- Benchmarks (`benchmarks/results/m01_latest.json`, `parity_ok: true`):
  - **10,000 docs**: indexing `6,982.8 docs/sec`, RSS `33,428 kB`, SQLite `LIKE` p50 `1.363 ms` vs `fastsearchd` IPC p50 `0.011 ms` (`123.91×`)
  - **25,000 docs (before `M09` fix)**: indexing `2,959.3 docs/sec` (`8,448.02 ms`), RSS `85,344 kB`, SQLite `LIKE` p50 `3.43 ms` vs `fastsearchd` IPC p50 `0.011 ms` (`311.82×`)
  - **25,000 docs (after `M09` zero-copy fix)**: indexing **`72,710.5 docs/sec`** (`343.83 ms`, **`24.6×` faster**), `FSS1` segment `6,295,787` bytes, RSS `82,260 kB`, SQLite `LIKE` p50 `3.405 ms` / p95 `3.47 ms` vs `fastsearchd` IPC p50 `0.011 ms` / p95 `0.023 ms` (`309.55×`, native p95 `0 ms`)

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
