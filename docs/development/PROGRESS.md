# Development Progress

## Current milestone

`M00`, `M01`, `M02`, and `M04` gates (`G00`, `G01`, `G02`, `G04`) **passed** with verified native Blood `0.0.28` compilation (using local Android NDK 29 Clang 20.0.0 / LLD 20.0.0), `mmap_ro`, atomic writes, `0600` Unix domain socket daemon (`fastsearchd`), live PHP ↔ Blood integration test, and reproducible `M01` benchmark.

## Completed

- `FS-001`–`FS-005` - Repository, Composer, Blood `0.0.28` native toolchain (`FS-003.5` verified via NDK 29 `clang 20.0.0` + `lld 20.0.0`), instructions, Pint/Larastan/PHPUnit/CI
- `FS-006`–`FS-009` (`M01` / `G01`) - Native Blood build (`431 KB` `fastsearchd`), search proof, live PHP ↔ Blood Unix socket IPC (`tests/Integration/NativeDaemonTest.php`), comparative `M01` benchmark (`benchmarks/scenarios/m01_compare.php`, `benchmarks/results/m01_latest.json`)
- `FS-010`–`FS-020` (`M02` / `G02`) - Blood core engine (`tokenize.blood`, `postings.blood`, `index.blood`, `engine_tests.blood`): 12/12 native tests passed
- `FS-021`–`FS-024`, `FS-026`–`FS-029` - `docs/index-format.md` v1, canonical delta-varint postings, `FSS1` bundle + CRC32C, `std.sys.Fs.write_atomic`, `std.os.mmap_ro` loader + native `TempDir`/`MemFs` tests
- `FS-030`–`FS-032`, `FS-035`, `FS-036` (`M04` / `G04`) - `docs/engine-protocol.md` v1, `engine/protocol.blood`, `engine/daemon.blood` (`0600` Unix socket server), PHP `ProtocolFrame`/`SocketConnection`/`SocketEngine`/`EngineLifecycle`
- `FS-037`–`FS-046` (`M05`) - Laravel config, service provider, `FastSearchable`, `ModelRegistry`, `DocumentMapper`, `IndexBuilder`, `IndexManager`, `QueryPlanner`, `CandidateResolver`, `SearchBuilder`, Artisan commands, SQLite `:memory:` differential/security/fallback tests
- `FS-047`–`FS-049`, `FS-051`, `FS-052` (`M06`) - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver` (Laravel 13-safe closures), `SyncWorker`, rollback/retry tests

## Remaining / Next

- `FS-033`, `FS-034` - Concurrent multi-client handling and stricter daemon resource limits in `fastsearchd`
- Multi-segment `manifest.json` publication & background compaction on disk (`M03` completion)
- MySQL `8.0`/`8.4` integration tests and 10-combination PHP `8.2`–`8.5` / Laravel `11`–`13` CI matrix (`G05`, `G06`)
- `FS-004.8` (`laravel/boost`) when setting up a Laravel dev/test fixture app
- Resolve `LICENSE` Apache-2.0 vs MIT mismatch (see [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md))

## Validation

- Native Blood (`engine/`, `blood 0.0.28`, `clang 20.0.0`, `lld 20.0.0`):
  - `blood check`: `ok: check`
  - `blood test --engine native --all-reaching`: `ok listed=0 picked=12 executed=12 passed=12 failed=0 skipped=0 refused=0`
  - `blood build -o /tmp/fastsearchd`: `ok: built fastsearch_engine.main -> /tmp/fastsearchd` (`431K`)
- PHP (`PHP 8.5.4`, `laravel/framework v13.50.0`, `orchestra/testbench 11.5.1`):
  - `vendor/bin/pint --test`: `passed`
  - `vendor/bin/phpstan analyse --memory-limit=512M` (level 8): `[OK] No errors`
  - `FASTSEARCH_BINARY=/tmp/fastsearchd vendor/bin/phpunit`: `OK (28 tests, 142 assertions)` (includes live `NativeDaemonTest` with 29 assertions)
- `M01` Benchmark (`benchmarks/results/m01_latest.json`, `10,000` docs, `100` iterations, `parity_ok: true`):
  - Indexing: `6,982.8 docs/sec` (`1,432.09 ms`), `FSS1` segment `2,493,987` bytes, daemon `VmRSS` `33,428 kB`
  - Query `'iphone'`: SQLite `LIKE` p50 `1.363 ms` / p95 `1.572 ms` vs `fastsearchd` IPC p50 `0.011 ms` / p95 `0.014 ms` (`123.91×` faster at p50)

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
