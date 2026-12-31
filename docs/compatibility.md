# Compatibility Matrix

> Record verified versions only after tests pass against those exact versions.

## Toolchain & Runtime Targets

| Component | Target Support | Notes / Verified Status |
| --- | --- | --- |
| PHP | `8.0+` (`8.0`–`8.5`) | `8.0`/`8.1` are EOL legacy compatibility targets. Verified locally on `8.5.4`. |
| Laravel | `8.x` through `13.x` | Verified locally on `v13.50.0` via `orchestra/testbench 11.5.1`. |
| Blood Compiler | Pinned `0.0.28` | Verified natively via local Android NDK 29 LLVM (`clang 20.0.0`, `lld 20.0.0`): `blood check` ok, `blood test --engine native --all-reaching` 12/12 passed, `blood build` (`431K` `fastsearchd`), `mmap_ro`, `0600` Unix socket daemon, live PHP IPC test passed (29 assertions). |
| Primary Database | MySQL `8.0` and `8.4` | Pending MySQL integration tests. Feature tests currently verified on SQLite `:memory:` only. |
| Future Databases | MariaDB (post-MVP), PostgreSQL (Phase 2), SQLite (testing/future) | SQLite `:memory:` used for unit/feature tests only (not a substitute for MySQL collations/transactions). |
| Platforms | Linux x86-64 (primary), Linux ARM64 (secondary), macOS ARM64 (dev) | Linux x86-64 (Ubuntu 26.04.1 LTS dev host). |
| Integrations | Laravel Scout, Laravel Octane, PHP-FPM | Pending tests. |

## Laravel × PHP Support Matrix (18 Combinations)

| Laravel | Supported PHP | FastSearch CI Combinations |
| --- | --- | --- |
| `8.x` | `7.3–8.1` (PHP `8.0+` only) | `8.0`, `8.1` |
| `9.x` | `8.0–8.2` | `8.0`, `8.1`, `8.2` |
| `10.x` | `8.1–8.3` | `8.1`, `8.2`, `8.3` |
| `11.x` | `8.2–8.4` | `8.2`, `8.3`, `8.4` |
| `12.x` | `8.2–8.5` | `8.2`, `8.3`, `8.4`, `8.5` |
| `13.x` | `8.3–8.6` | `8.3`, `8.4`, `8.5` |
| `7.x` and older | Legacy | Out of scope |

## Compatibility Notes Observed During Testing

- **Laravel 13.x `HasEvents::observe()` during trait boot**: Calling `static::observe(...)` inside `FastSearchable::bootFastSearchable()` triggers `LogicException: bootIfNotBooted may not be called while booting` in `laravel/framework v13.50.0` because `registerObserver()` instantiates `new static`. `FastSearchable` instead registers `static::created()`, `static::updated()`, `static::deleted()`, `static::restored()`, and `static::forceDeleted()` closures directly, which works across Laravel `8.x`–`13.x` without instantiating the model during boot.
- **Named migration class**: `database/migrations/2026_01_01_000000_create_fastsearch_changes_table.php` uses a named class (`CreateFastsearchChangesTable`) for compatibility with Laravel `8.0`–`8.36` as well as `8.37`–`13.x`.

## Shared PHP 8.0 Syntax Policy

| PHP Feature | Minimum PHP | Allowed in Shared Package Code |
| --- | --- | --- |
| Typed properties | `7.4` | Yes |
| Union types | `8.0` | Yes |
| `match` expressions | `8.0` | Yes |
| Constructor promotion | `8.0` | Yes |
| Attributes | `8.0` | Yes |
| Null-safe operator (`?->`) | `8.0` | Yes |
| `enum` | `8.1` | No |
| `readonly` properties | `8.1` | No |
| `readonly` classes | `8.2` | No |
| Typed class constants | `8.3` | No |

## Protocol & Index Compatibility

- **Engine Protocol v1** (`docs/engine-protocol.md`): Magic `FSCH`, version `1`, 16-byte LE header + UTF-8 JSON payload, max frame `16_777_216` bytes.
- **Index Segment Format v1** (`docs/index-format.md`): `FSS1` bundle (24-byte LE header + payload + 4-byte CRC32C trailer), delta + canonical unsigned varint posting lists.
- Breaking changes to either version require incrementing the header version and documenting rebuild behavior here.
