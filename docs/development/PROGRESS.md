# Development Progress

## Current milestone

`M00`, `M01`, `M02`, `M03`, `M04`, and `M09` core performance gates (`G00`–`G04`, `G09` initial 100k suite) are verified; `M05`, `M06`, `M07` (autocomplete, fuzzy, ranking, bitmap/numeric filter engine), `M08` (fuzzing, peer-UID, `SIGPIPE`, bounded limits, SHA-256 `BinaryVerifier`), and `M10` docs (`installation.md`, `eloquent.md`, `synchronization.md`, `security.md`, `performance.md`, `README.md`) are complete and verified.

## Completed

- `FS-001`–`FS-005` - Repository, Composer (`php: ^8.2`, Laravel `11–13`), Blood `0.0.28` native toolchain (`FS-003.5`), instructions, Pint/Larastan/PHPUnit/CI (10-combo matrix, `actions/checkout@v5`, Oracle MySQL `8.0`/`8.4` service job)
- `FS-006`–`FS-009` (`M01` / `G01`) - Native Blood build (`fastsearchd`), search proof, live PHP ↔ Blood Unix socket IPC (`tests/Integration/NativeDaemonTest.php`), comparative benchmarks (`benchmarks/scenarios/m01_compare.php`, `benchmarks/results/m01_latest.json`)
- `FS-010`–`FS-020` (`M02` / `G02`) - Blood core engine (`tokenize.blood`, `postings.blood`, `index.blood`, `engine_tests.blood`): 18/18 native tests passed
- `FS-021`–`FS-029` (`M03` / `G03`) - `docs/index-format.md` v1, canonical delta-varint postings, `FSS1` bundle + CRC32C, `engine/manifest.blood`, `engine/mapped.blood` (`MappedSegment` zero-hydration `mmap_ro` reader)
- `FS-030`–`FS-036` (`M04` / `G04`) - `docs/engine-protocol.md` v1, `engine/protocol.blood`, `engine/daemon.blood` (`0600` Unix socket, peer-UID, `send_all` `MSG_NOSIGNAL`, per-request connections, bounded limits, `MappedSegment` swap on commit/compact, `suggest`/`fuzzy` opcodes), PHP `ProtocolFrame`/`SocketConnection`/`SocketEngine`/`EngineLifecycle`
- `FS-037`–`FS-046` (`M05`) - Laravel config, service provider, `FastSearchable`, PHP 8.2 `readonly` service classes, 12 Artisan commands, SQLite `:memory:` and `11.8.6-MariaDB` differential/security/fallback tests, portable `ESCAPE '!'`
- `FS-047`–`FS-049`, `FS-051`, `FS-052` (`M06`) - Durable `fastsearch_changes` migration, `ChangeRepository`, `ModelObserver`, `SyncWorker`, InnoDB rollback/retry tests
- `FS-054`, `FS-055`, `FS-057`–`FS-059` (`M07` subset) - `engine/filters.blood` (`BitSet`, `FilterIndex`), `engine/advanced.blood` (`suggest`, `search_fuzzy`, `search_ranked`)
- `FS-061`, `FS-062`, `FS-064`, `FS-067`, `FS-068` (`M08` subset) - `engine/fuzz_tests.blood` (64-seed fuzz sweep, byte-by-byte CRC32C bit-flip rejection, path-traversal rejection), peer-UID verification, `BinaryVerifier` + `fastsearch:install` SHA-256 verification (`tests/Unit/BinaryVerifierTest.php`)
- `FS-072`, `FS-075`, `FS-078` (`M09` / `G09`) - Zero-copy indexing (`72k docs/sec`), cold `MappedSegment` serving (`2.17 MiB` idle, `32.4–40.7 MiB` cold RSS at 100k), and 4-way 100k competitor benchmark (`benchmarks/scenarios/competitor_compare.php`, `benchmarks/results/competitor_100k.json`: **`4,443×`** vs `11.8.6-MariaDB LIKE`, **`810×`** vs SQLite `LIKE`, **`2.06×`** vs in-process SQLite FTS5 trigram over Unix socket IPC)
- `FS-082`, `FS-083` (stateless C ABI + FFI binding) - `engine/cabi.blood`, `src/Connections/FFIConnection.php`, `tests/Integration/FfiLibraryTest.php` verified live via `php -d ffi.enable=1` against `libfastsearch.so` (`137K`)
- `FS-084` (Linux x86-64 release packaging workflow) - `.github/workflows/release.yml` building release `fastsearchd`, `libfastsearch.so`, `fastsearch.h`, and `SHA256SUMS.txt` on `v*` tags
- `FS-085` (local verified binary mode), `FS-086`–`FS-088` (`M10` docs) - `fastsearch:install`, `fastsearch:benchmark` (13 Artisan commands total), `CHANGELOG.md`, `SECURITY.md`, `CONTRIBUTING.md`, `docs/upgrade-guide.md`, `docs/installation.md`, `docs/eloquent.md`, `docs/synchronization.md`, `docs/security.md`, `docs/performance.md`, updated `README.md`

## Remaining / External Blockers

- **Remote CI verification** of the Oracle MySQL `8.0`/`8.4` service job and 10-combination PHP `8.2`–`8.5` × Laravel `11`–`13` matrix (local DB is `11.8.6-MariaDB`, already verified)
- **`LICENSE` mismatch**: Apache-2.0 vs MIT (awaiting owner decision)
- **`M07` optional/future**: wiring `FilterIndex` into `daemon.blood`, `FS-056` (hybrid planner pushdown), `FS-060` (Laravel Scout adapter)
- **`M09` optional/future**: streaming disk-backed batch writer to lower *build-time* peak RSS (`234–310 MiB` at 100k docs; steady-state cold serving RSS is already `32.4 MiB`), embedded `libfastsearch.so` evaluation (`FS-082`/`FS-083`)
- **`FS-084` / `FS-089` / `FS-090`**: release artifact publishing, cross-platform binary builds, beta testing, `v1.0.0` release
- **`FS-004.8` (`laravel/boost`)**: deferred to dev/test Laravel fixture app setup

## Validation

- Native Blood (`engine/`, `blood 0.0.28`, NDK 29 `clang 20.0.0` / `lld 20.0.0`):
  - `blood check`: `ok: check`
  - `blood lint`: `ok: 0 lint findings`
  - `blood test --engine native --all-reaching`: `ok listed=0 picked=18 executed=18 passed=18 failed=0 skipped=0 refused=0`
  - `blood build -o /tmp/fastsearchd`: `ok: built fastsearch_engine.main -> /tmp/fastsearchd`
  - `blood build --emit cdylib --emit-header /tmp/fastsearch.h -o /tmp/libfastsearch.so`: `ok: built fastsearch_engine -> /tmp/libfastsearch.so` (`137K`)
- PHP (`PHP 8.5.4`, `laravel/framework v13.50.0`, `orchestra/testbench 11.5.1`):
  - `vendor/bin/pint --test`: `passed`
  - `vendor/bin/phpstan analyse --memory-limit=512M` (level 8): `[OK] No errors` (37 files)
  - `php -d ffi.enable=1 vendor/bin/phpunit` (with live `FASTSEARCH_BINARY`, `FASTSEARCH_LIBRARY`, and `FASTSEARCH_MYSQL_*` against `11.8.6-MariaDB`): `OK (32 tests, 203 assertions)` (`0.519 s`, 0 skipped)
- 4-way 100k Competitor Benchmark (`benchmarks/results/competitor_100k.json`, `parity_ok: true`):
  - `11.8.6-MariaDB` InnoDB `LIKE`: p50 `75.534 ms` / p95 `76.869 ms` (`4,443×` slower than `fastsearchd` IPC)
  - SQLite `3.46.1` `LIKE`: p50 `13.775 ms` / p95 `14.042 ms` (`810×` slower than `fastsearchd` IPC)
  - SQLite `3.46.1` FTS5 (`trigram`): p50 `0.035 ms` / p95 `0.038 ms` (`2.06×` slower than `fastsearchd` IPC)
  - Blood `fastsearchd` (`MappedSegment` cold `mmap_ro` + IPC): p50 **`0.017 ms`** / p95 **`0.021 ms`** (native **`0.001 ms`**), `71,866.4 docs/sec`, `2.17 MiB` idle RSS, `40.7 MiB` cold serving RSS

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
