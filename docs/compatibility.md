# Compatibility Matrix

> Record verified versions only after tests pass against those exact versions.

## Toolchain & Runtime Targets

| Component | Target Support | Notes / Verified Status |
| --- | --- | --- |
| PHP | `8.0+` (`8.0`–`8.5`) | `8.0`/`8.1` are EOL legacy compatibility targets. Verified locally on `8.5.4`. |
| Laravel | `8.x` through `13.x` | Verified locally on `v13.50.0` via `orchestra/testbench 11.5.1`. |
| Blood Compiler | Pinned `0.0.28` | Independent of PHP/Laravel versions (`check`, `lint`, `test --engine vm` pass; native `build`/`test` pending Clang 16+). |
| Primary Database | MySQL `8.0` and `8.4` | Pending integration tests. |
| Future Databases | MariaDB (post-MVP), PostgreSQL (Phase 2), SQLite (testing/future) | - |
| Platforms | Linux x86-64 (primary), Linux ARM64 (secondary), macOS ARM64 (dev) | Linux x86-64 (dev host). |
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

Document engine protocol versions, binary index format versions, and any breaking upgrade/rebuild requirements here as they are introduced.
