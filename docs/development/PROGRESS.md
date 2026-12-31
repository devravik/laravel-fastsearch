# Development Progress

## Current milestone

`M00`–`M06` unblocked implementation completed across specification, Blood engine (VM-verified), PHP transport, Laravel/Eloquent integration, and durable outbox synchronization. Native binary linking (`FS-003.5` / Gate `G00` and `G01` native benchmarks) remains blocked locally until Clang 16+ / `lld` is installed.

## Completed

- `FS-001` - Repository structure initialized (`src/`, `config/`, `database/migrations/`, `tests/`, `benchmarks/`, `docs/`, `.gitignore`)
- `FS-002` - Composer package configured (`composer.json`, validated with `composer validate --strict`)
- `FS-003.1`–`FS-003.4` - Blood `0.0.28` workspace initialized and pinned in `engine/package.blood`; `blood check` and `blood test --engine vm` pass
- `FS-004.1`–`FS-004.7` - Agent instructions (`AGENTS.md`, `CLAUDE.md`, `engine/AGENTS.md`), `.agents/skills/*`, `.claude/skills` symlink, and Boost guidelines
- `FS-005` - Orchestra Testbench (`11.5.1`), PHPUnit (`12.5.52`), Laravel Pint (`1.33.0`), Larastan (`3.16.0`), and `.github/workflows/ci.yml` configured
- `FS-021` - Index storage specification (`docs/index-format.md`, v1 binary envelope, CRC32C, delta-varint postings, `FSS1` bundle, `manifest.json`)
- `FS-030` - Engine wire protocol specification (`docs/engine-protocol.md`, v1 `FSCH` 16-byte LE header + UTF-8 JSON framing, opcodes, status codes)
- `FS-010`–`FS-020` (VM-verified) - Blood core engine (`engine/tokenize.blood`, `engine/postings.blood`, `engine/index.blood`, `engine/engine_tests.blood`): normalization, tokenization, UTF-8 trigrams, sorted posting set ops, exact/prefix/contains/tokens search, candidate-limit truncation safety, upsert/delete/tombstones/compact
- `FS-022`, `FS-023`, `FS-026`–`FS-029` (VM-verified; `MemFs` test tagged `native`) - Canonical delta-varint encoding/decoding (`bind.read_uleb128` + canonical check), `FSS1` binary segment bundle with CRC32C (`std.hash.crc32c`), magic/version/length/corruption validation
- `FS-035`, `FS-036` - PHP transport & daemon lifecycle (`src/Exceptions/*`, `src/Contracts/EngineInterface.php`, `src/Connections/ProtocolFrame.php`, `src/Connections/SocketConnection.php`, `src/Engines/SocketEngine.php`, `src/Engines/EngineLifecycle.php`) with forked Unix socket mock daemon tests
- `FS-037`–`FS-046` - Laravel/Eloquent integration (`config/fastsearch.php`, `src/FastSearchServiceProvider.php`, `src/FastSearchManager.php`, `src/Concerns/FastSearchable.php`, `src/Indexing/*`, `src/Query/*`, `src/Console/*`), SQL fallback, grouped `WHERE` safety, escaped `LIKE` wildcards, non-searchable column restriction, exact pagination/soft-delete/tenant-isolation SQLite integration tests
- `FS-047`–`FS-049`, `FS-051`, `FS-052` - Durable outbox synchronization (`database/migrations/2026_01_01_000000_create_fastsearch_changes_table.php`, `src/Synchronization/ChangeRepository.php`, `src/Synchronization/ModelObserver.php`, `src/Synchronization/SyncWorker.php`) with transaction-rollback and retry tests

## In progress

- `FS-003.5` - Native executable build (`blood build` / native `blood test`) blocked locally because Clang 16+ (`clang`, `lld`) is not installed

## Blocked

- `FS-003.5` / `G00` / `G01`: `clang` (Clang 16+) and `lld` are missing locally, so native Blood compilation, `MemFs` native test (`@tag("native")`), native Unix socket daemon loop, and `fastsearchd` benchmarks cannot run yet.
- `FS-004.8`: Laravel Boost (`laravel/boost`) installation applies when creating the Laravel development/test fixture application.
- Real MySQL `8.0`/`8.4` integration tests and full 18-combination PHP/Laravel CI matrix have not yet been executed locally (tests currently verified on `PHP 8.5.4` + `laravel/framework v13.50.0` + SQLite `:memory:`).

## Validation

- Last native check & VM test run (`engine/`, `blood 0.0.28`): `blood check` ok; `blood test --engine vm --all-reaching --skip-tag native` passed (10 passed, 0 failed, 0 refused); `blood lint` reported 9 `unwired_export` warnings (expected until the native socket daemon loop is wired into `main.blood`).
- Last PHP check run (`PHP 8.5.4`, `laravel/framework v13.50.0`): see exact final output recorded after final edit.
- Last benchmark run: Not started (blocked on native `fastsearchd` build with Clang 16+).

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).

## Next milestone gate

- `G00` / `G01` - Install Clang 16+ and `lld` locally to verify `blood build`, native `blood test` (including `@tag("native")`), implement the Blood Unix socket server (`FS-031`–`FS-034`), and run `M01` benchmarks (`FS-006`–`FS-009`).
- Resolve `LICENSE` vs MIT alignment (see [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md)).
- Run MySQL `8.0`/`8.4` integration tests and CI compatibility matrix.

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
