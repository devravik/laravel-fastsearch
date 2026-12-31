# Development Progress

## Current milestone

`M00` - Project foundation (awaiting Clang 16+ installation locally for native Blood binary build in `FS-003.5` / Gate `G00`)

## Completed

- `FS-001` - Repository structure initialized (`src/`, `config/`, `database/migrations/`, `tests/`, `benchmarks/`, `docs/`, `.gitignore`)
- `FS-002` - Composer package configured (`composer.json`, validated with `composer validate --strict`)
- `FS-003.1`–`FS-003.4` - Blood `0.0.28` workspace initialized and pinned in `engine/package.blood`; `blood check`, `blood lint`, and `blood test --engine vm` pass
- `FS-004.1`–`FS-004.7` - Agent instructions (`AGENTS.md`, `CLAUDE.md`, `engine/AGENTS.md`), `.agents/skills/*` (including pinned Blood `0.0.28` skill), `.claude/skills` symlink, and Boost guidelines (`resources/boost/guidelines/core.blade.php`)
- `FS-005` - Orchestra Testbench (`11.5.1`), PHPUnit (`12.5.52`), Laravel Pint (`1.33.0`), Larastan (`3.16.0`), and `.github/workflows/ci.yml` configured

## In progress

- `FS-003.5` - Native executable build (`blood build` / native `blood test`) blocked locally because Clang 16+ (`clang`, `lld`) is not installed on this machine

## Ready

- `FS-006` - Validate native Blood functionality (`M01`, once Clang 16+ is installed for native builds)

## Blocked

- `FS-003.5`: `clang` (Clang 16+) is missing locally, so native `blood test` / `blood build` cannot link executables (`blood test --engine vm` passes).
- `FS-004.8`: Laravel Boost (`laravel/boost`) installation applies when creating the Laravel development/test fixture application.

## Validation

- Last native check/lint/VM test run (`engine/`, `blood 0.0.28`): `blood check` ok, `blood lint` 0 findings, `blood test --engine vm` 1 passed / 0 failed
- Last PHP check run (`PHP 8.5.4`, `laravel/framework v13.50.0`): `vendor/bin/pint --test` passed, `vendor/bin/phpstan analyse` level 8 passed (0 errors), `vendor/bin/phpunit` passed (1 test, 1 assertion)
- Last benchmark run: Not started (`M01` / `M09`)

## Important decisions

- Native engine implemented in Blood (`0.0.28`) - see [ADR-001](../decisions/ADR-001-native-engine-language.md).
- Phase 1 communication uses a local daemon over Unix domain sockets - see [ADR-002](../decisions/ADR-002-local-daemon.md).
- Persistent storage uses immutable segments - see [ADR-003](../decisions/ADR-003-index-storage-format.md).
- SQL remains the authoritative record store - see [ADR-004](../decisions/ADR-004-sql-authority.md).
- Index synchronization follows an explicit eventual-consistency model - see [ADR-005](../decisions/ADR-005-index-consistency.md).

## Next milestone gate

- `G00` - Repository and toolchains ready (remaining: install Clang 16+ + `lld` locally to verify `blood build` and native `blood test`, and resolve `LICENSE` vs MIT alignment).

## Known limitations

- See [`KNOWN_ISSUES.md`](KNOWN_ISSUES.md).
