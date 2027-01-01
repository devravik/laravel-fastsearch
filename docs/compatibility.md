# Compatibility Matrix

> Record verified versions only after tests pass against those exact versions.

## Final Supported Matrix

| Component | Supported Versions | Notes / Verified Status |
| --- | --- | --- |
| PHP | `8.2+` (`8.2`–`8.5`) | PHP `8.2` is a legacy compatibility target as of January 2027. Verified locally on `8.5.4`. |
| Laravel | `11.x`, `12.x`, `13.x` | Laravel `11.x` is a legacy compatibility target as of January 2027. Verified locally on `v13.50.0` via `orchestra/testbench 11.5.1`. |
| Blood Compiler | Pinned `0.0.28` | Verified natively via local Android NDK 29 LLVM (`clang 20.0.0`, `lld 20.0.0`): `blood check` ok, `blood lint` 0 findings, `blood test --engine native --all-reaching` 12/12 passed, `blood build` (`431K` `fastsearchd`), `mmap_ro`, `0600` Unix socket daemon, live PHP IPC test passed (29 assertions). |
| Primary Database | MySQL `8.0`, `8.4` LTS | Verified end-to-end against local `11.8.6-MariaDB-5ubuntu0.1` (`utf8mb4`) + live `fastsearchd`. Oracle MySQL `8.0`/`8.4` CI run pending. |
| Future Databases | PostgreSQL (Phase 2), MariaDB (Phase 2) | `11.8.6-MariaDB` verified via `tests/Integration/MySqlIntegrationTest.php`; SQLite `:memory:` used for unit/feature tests. |
| Platforms | Linux `x86-64`, `ARM64` | Verified on Linux `x86-64` (Ubuntu 26.04.1 LTS dev host). |
| Integrations | Laravel Scout (`^10.0 \|\| ^11.0`), Laravel Octane, PHP-FPM | Laravel Scout driver & Artisan install verified across Laravel `11.x`–`13.x`. |

## CI Testing Matrix (10 Combinations)

| Laravel | PHP 8.2 | PHP 8.3 | PHP 8.4 | PHP 8.5 |
| --- | --- | --- | --- | --- |
| `11.x` | Yes | Yes | Yes | — |
| `12.x` | Yes | Yes | Yes | Yes |
| `13.x` | — | Yes | Yes | Yes |

Laravel versions below `11.x` and PHP versions below `8.2` are out of scope. Upstream security support differs from package compatibility; recommend newer supported PHP and Laravel releases for production.

## Compatibility Notes Observed During Testing

- **Laravel 13.x `HasEvents::observe()` during trait boot**: Calling `static::observe(...)` inside `FastSearchable::bootFastSearchable()` triggers `LogicException: bootIfNotBooted may not be called while booting` in `laravel/framework v13.50.0` because `registerObserver()` instantiates `new static`. `FastSearchable` instead registers `static::created()`, `static::updated()`, `static::deleted()`, `static::restored()`, and `static::forceDeleted()` closures directly, which works across Laravel `11.x`–`13.x` without instantiating the model during boot.
- **Portable `LIKE ... ESCAPE '!'`**: `SearchBuilder` uses `!` (escaping `!`, `%`, `_`) instead of `\`, because MySQL/MariaDB treat `'\'` in `ESCAPE '\'` as an unterminated string literal unless `NO_BACKSLASH_ESCAPES` is enabled. Verified on both SQLite `:memory:` and `11.8.6-MariaDB`.

## Shared PHP 8.2 Syntax Policy

| PHP Feature | Minimum PHP | Allowed in Shared Package Code |
| --- | --- | --- |
| Constructor property promotion | `8.0` | Yes |
| Union types / `match` / attributes / `?->` | `8.0` | Yes |
| `enum` | `8.1` | Yes |
| `readonly` properties | `8.1` | Yes |
| Intersection types | `8.1` | Yes |
| `readonly` classes | `8.2` | Yes |
| Typed class constants | `8.3` | No |

## Protocol & Index Compatibility

- **Engine Protocol v1** (`docs/engine-protocol.md`): Magic `FSCH`, version `1`, 16-byte LE header + UTF-8 JSON payload, max frame `16_777_216` bytes.
- **Index Segment Format v1** (`docs/index-format.md`): `FSS1` bundle (24-byte LE header + payload + 4-byte CRC32C trailer), delta + canonical unsigned varint posting lists.
- Breaking changes to either version require incrementing the header version and documenting rebuild behavior here.
