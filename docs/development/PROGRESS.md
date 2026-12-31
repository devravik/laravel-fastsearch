# Development Progress

## Current milestone

`M00`, `M01`, `M02`, `M03`, and `M04` gates (`G00`–`G04`) **passed** with verified native Blood `0.0.28` compilation (Android NDK 29 Clang 20.0.0 / LLD 20.0.0), atomic `manifest.json` generation swaps, `mmap_ro` persistence, `0600` peer-UID-checked Unix domain socket daemon (`fastsearchd`) with bounded resource limits, 64-seed parser fuzzing, live PHP ↔ Blood integration tests, and PHP `8.2` `readonly` service modernization.

## Completed

- `FS-001`–`FS-005` - Repository, Composer (`php: ^8.2`, Laravel `11–13`), Blood `0.0.28` native toolchain (`FS-003.5`), instructions, Pint/Larastan/PHPUnit/CI (10-combo matrix, `actions/checkout@v5`)
- `FS-006`–`FS-009` (`M01` / `G01`) - Native Blood build (`fastsearchd`), search proof, live PHP ↔ Blood Unix socket IPC (`tests/Integration/NativeDaemonTest.php`), comparative `M01` benchmark (`benchmarks/results/m01_latest.json`)
- `FS-010`–`FS-020` (`M02` / `G02`) - Blood core engine (`tokenize.blood`, `postings.blood`, `index.blood`, `engine_tests.blood`): 15/15 native tests passed
- `FS-021`–`FS-029` (`M03` / `G03`) - `docs/index-format.md` v1, canonical delta-varint postings, `FSS1` bundle + CRC32C, `engine/manifest.blood` (atomic `manifest.json` + generation swap + path-traversal validation), `std.os.mmap_ro` loader + restart recovery tests
- `FS-030`–`FS-032`, `FS-034`–`FS-036` (`M04` / `G04`) - `docs/engine-protocol.md` v1, `engine/protocol.blood`, `engine/daemon.blood` (`0600` Unix socket, peer-UID check, bounded query/batch/field/index/connection limits), PHP `ProtocolFrame`/`SocketConnection`/`SocketEngine`/`EngineLifecycle`
- `FS-037`–`FS-046` (`M05`) - Laravel config, service provider, `FastSearchable`, PHP 8.2 `readonly` service classes (`SocketEngine`, `DocumentMapper`, `IndexBuilder`, `IndexManager`, `QueryPlanner`, `CandidateResolver`, `ChangeRepository`, `ModelObserver`, `SyncWorker`), Artisan commands, SQLite `:memory:` differential/security/fallback tests
- `FS-047`–`FS-049`, `FS-051`, `FS-052` (`M06`) - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver`, `SyncWorker`, rollback/retry tests
- `FS-061`, `FS-062`, `FS-064`, `FS-067` (`M08` subset) - `engine/fuzz_tests.blood` (64-seed arbitrary-bytes fuzz sweep across postings/segment/frame/manifest decoders, full byte-by-byte CRC32C bit-flip rejection, manifest path-traversal rejection), peer-UID Unix socket verification, oversized query rejection

## Remaining / Next

- `FS-033` - Concurrent multi-client handling in `fastsearchd` (currently sequential accept loop)
- Oracle MySQL `8.0`/`8.4` integration tests (local server is `11.8.6-MariaDB`, now verified via `tests/Integration/MySqlIntegrationTest.php`) and full 10-combination CI matrix verification (`G05`, `G06`)
- `M07` (`FS-054`–`FS-060`) - Native bitmap filters, numeric range filters, BM25 relevance ranking, typo tolerance, autocomplete, Laravel Scout adapter
- `FS-004.8` (`laravel/boost`) when setting up a Laravel dev/test fixture app
- Resolve `LICENSE` Apache-2.0 vs MIT mismatch (see [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md))

## Validation

- Native Blood (`engine/`, `blood 0.0.28`, `clang 20.0.0`, `lld 20.0.0`):
  - `blood check`: `ok: check`
  - `blood lint`: `ok: 0 lint findings`
  - `blood test --engine native --all-reaching`: `ok listed=0 picked=15 executed=15 passed=15 failed=0 skipped=0 refused=0`
  - `blood test --engine native -k "arbitrary bytes" --seeds 0:64`: `ok listed=0 picked=1 executed=1 passed=1 failed=0 skipped=0 refused=0` (`pass cases=64`)
  - `blood build -o /tmp/fastsearchd`: `ok: built fastsearch_engine.main -> /tmp/fastsearchd`
- PHP (`PHP 8.5.4`, `laravel/framework v13.50.0`, `orchestra/testbench 11.5.1`):
  - `vendor/bin/pint --test`: `passed`
  - `vendor/bin/phpstan analyse --memory-limit=512M` (level 8): `[OK] No errors`
  - `FASTSEARCH_BINARY=/tmp/fastsearchd vendor/bin/phpunit` (with `FASTSEARCH_MYSQL_*` against local `11.8.6-MariaDB`): `OK (29 tests, 178 assertions)`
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
