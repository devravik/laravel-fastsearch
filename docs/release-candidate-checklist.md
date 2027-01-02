# Release-Candidate Checklist (`v0.3.0-rc.1`)

All local verification items below were executed on `PHP 8.5.4`, `Blood 0.0.28`, `Laravel 11.x`–`13.x`, Docker `mysql:8.4.4`, and verified against GitHub Actions CI (`PHP 8.2`–`8.5` × `Laravel 11`–`13`, `MySQL 8.0` & `8.4`, `Blood 0.0.28`, and Linux `x86_64` / `ARM64` release builds).

## 1. Binary Installation, Authenticity & Platform Checks

- [x] `fastsearch:install --binary=... --sha256=...` verifies 64-hex SHA-256 and atomically installs `fastsearchd` (`0755`).
- [x] `fastsearch:install --url=https://... --checksums-url=https://...` enforces HTTPS, parses `SHA256SUMS.txt`, rejects insecure `http://`, and verifies Linux 64-bit ELF `x86_64` / `aarch64` headers (`BinaryVerifierTest`, `SynchronizationAndCommandsTest`).
- [x] Remote GitHub Actions `release.yml` Linux `x86_64` and `ARM64` (`ubuntu-24.04-arm`) artifact builds and `SHA256SUMS.txt` verified across beta releases.

## 2. Upgrade & Rollback Compatibility

- [x] Atomic upgrade failure (checksum mismatch) preserves the existing working `fastsearchd` binary (`UpgradeCompatibilityTest`).
- [x] `fastsearch:install --force` runs idempotently across reinstalls.
- [x] `verify_segment_mmap` supports both `FSS1` v1 and v2 segments (`storage.blood`).

## 3. Index Rebuilding, Durability & Crash Recovery

- [x] Leftover `.tmp/` directories cleaned on graceful shutdown without corrupting committed generations (`ConcurrentDaemonTest`, `SyncAndRecoveryStressTest`).
- [x] `--max-temp-mb 1` returns `TEMP_LIMIT_EXCEEDED` cleanly while preserving the prior committed generation (`SyncAndRecoveryStressTest`).
- [x] Async `commitAsync()` / `compactAsync()` + `jobStatus()` + `waitForJob()` handle duplicate submissions and return `JOB_NOT_FOUND` cleanly for unknown/post-restart `job_id`s while preserving committed generations (`ConcurrentDaemonTest`).
- [x] Generation invalidation across workers, field/tenant updates, deletes, compaction, and daemon restart verified (`NativeDaemonTest`).
- [x] 20-cycle upsert/delete/compact/restart soak test passed (`fs113_soak.json`, `0` stale `.tmp`, `all_assertions_passed: true`).

## 4. Synchronization, Schema Validation & Datetime Authority

- [x] Outbox `SyncWorker` coalesces duplicate events, processes burst creates/updates/deletes, and recovers after transient daemon outages (`SyncAndRecoveryStressTest`).
- [x] `MySqlIntegrationTest` passed on Oracle MySQL `8.0` and `8.4`, verifying InnoDB rollback isolation and Eloquent scopes.
- [x] Native schema validation enforces `FIELD_NOT_FILTERABLE`, `FIELD_NOT_SORTABLE`, and `FIELD_NOT_SEARCHABLE` (`NativeDaemonTest`).
- [x] Timezone normalization verified for Carbon, ISO-8601 offsets, and naive midnight/DST strings across `UTC`, `Asia/Kolkata`, and `America/New_York` (`TimezoneNormalizationTest`).

## 5. Authorization & Tenant Isolation

- [x] Eloquent `Mode A` preserves global/local scopes, soft deletes, and relationships before pagination (`EloquentSearchTest`).
- [x] Direct Index Search (`Mode C`) enforces `require_tenant`, `forTenant()`, and `authorizeIndex()` **before** native pagination and facet aggregation (`DirectSearchTest`, `NativeDaemonTest`).

## 6. Quality Gates & 7-Day RC Acceptance Period

- [x] `blood check && blood lint && blood test --engine native --all-reaching`: `35 / 35` passed (`0` lint findings).
- [x] `composer validate --strict`, `pint --test`, `phpstan` level 8 (`0` errors), `phpunit`: `119 / 119` passed (`1,024` assertions, `0` skips).
- [x] Remote GitHub Actions 10-combo CI matrix execution verified on every PR.
- [ ] **7-day `v0.3.0-rc.1` soak & external validation** (feature-frozen until `v0.3.0` stable):
  - 1M-document mixed read/write workload (`0` unexpected errors)
  - 24-hour continuous stress test (no uncontrolled memory growth)
  - 10–100 concurrent clients (`0` crashes or deadlocks)
  - Forced daemon termination & interrupted compaction recovery
  - Upgrade verification from `v0.3.0-beta.26` and external Laravel app validation
