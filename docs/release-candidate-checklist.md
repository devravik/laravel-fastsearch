# Pre-Beta Release-Candidate Checklist

All local verification items below were executed against commit `fac5f46`+ on `PHP 8.5.4`, `Blood 0.0.28`, `Laravel 11.x`–`13.x`, Docker `mysql:8.0.41` & `mysql:8.4.4`, `meilisearch:v1.12.8`, and `typesense:27.1`.

## 1. Binary Installation, Authenticity & Platform Checks

- [x] `fastsearch:install --binary=... --sha256=...` verifies 64-hex SHA-256 and atomically installs `fastsearchd` (`0755`).
- [x] `fastsearch:install --url=https://... --checksums-url=https://...` enforces HTTPS, parses `SHA256SUMS.txt`, rejects insecure `http://`, and verifies Linux 64-bit ELF `x86_64` / `aarch64` headers (`BinaryVerifierTest`, `SynchronizationAndCommandsTest`).
- [ ] Remote GitHub Actions `release.yml` ARM64 (`ubuntu-24.04-arm`) artifact build execution (`FS-108` — awaits push/workflow trigger).

## 2. Upgrade & Rollback Compatibility

- [x] Atomic upgrade failure (checksum mismatch) preserves the existing working `fastsearchd` binary (`UpgradeCompatibilityTest`).
- [x] `fastsearch:install --force` runs idempotently across reinstalls.
- [x] `verify_segment_mmap` supports both `FSS1` v1 and v2 segments (`storage.blood`).

## 3. Index Rebuilding, Durability & Crash Recovery

- [x] Leftover `.tmp/` directories cleaned on graceful shutdown without corrupting committed generations (`ConcurrentDaemonTest`, `SyncAndRecoveryStressTest`).
- [x] `--max-temp-mb 1` returns `TEMP_LIMIT_EXCEEDED` cleanly while preserving the prior committed generation (`SyncAndRecoveryStressTest`).
- [x] Async `commitAsync()` / `compactAsync()` + `jobStatus()` + `waitForJob()` handle duplicate submissions and return `JOB_NOT_FOUND` cleanly for unknown/post-restart `job_id`s while preserving committed generations (`ConcurrentDaemonTest`).
- [x] 20-cycle upsert/delete/compact/restart soak test passed (`fs113_soak.json`, `0` stale `.tmp`, `all_assertions_passed: true`).

## 4. Synchronization & Database Authority

- [x] Outbox `SyncWorker` coalesces duplicate events, processes burst creates/updates/deletes, and recovers after transient daemon outages (`SyncAndRecoveryStressTest`).
- [x] `MySqlIntegrationTest` (`23` assertions) passed on both Oracle MySQL `8.0.41` and `8.4.4`, verifying InnoDB rollback isolation and Eloquent scopes.

## 5. Authorization & Tenant Isolation

- [x] Eloquent `Mode A` preserves global/local scopes, soft deletes, and relationships before pagination (`EloquentSearchTest`).
- [x] Direct Index Search (`Mode C`) enforces `require_tenant`, `forTenant()`, and `authorizeIndex()` **before** native pagination and facet aggregation (`DirectSearchTest`, `NativeDaemonTest`).

## 6. Fresh Laravel 11–13 Installations & Quality Gates

- [x] Fresh `laravel/laravel ^11.0` on Docker `php:8.2.37` (`fastsearch:install`, `migrate`, `fastsearch:doctor`).
- [x] Fresh `laravel/laravel ^12.0` on Docker `php:8.3.38` (`fastsearch:install`, `migrate`, `fastsearch:doctor`).
- [x] Fresh `laravel/laravel ^13.0` on host `PHP 8.5.4` (`fastsearch:install`, `migrate`, `start`, `doctor`, `status`, `stop`).
- [x] `blood check && blood lint && blood test --engine native --all-reaching`: `29 / 29` passed (`0` lint findings).
- [x] `composer validate --strict`, `pint --test`, `phpstan` level 8 (`0` errors), `phpunit`: `64 / 64` passed (`507` assertions, `0` skips).
- [ ] Remote GitHub Actions 10-combo CI matrix execution (`FS-092` — awaits push of `69dc043`+).
