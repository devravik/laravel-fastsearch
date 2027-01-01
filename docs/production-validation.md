# Production Deployment & Reliability Validation (`FS-151`)

This document records the pre-beta production validation evidence executed against dedicated test applications, Dockerized databases, and fault-injection scenarios.

## 1. Fresh Framework & PHP Matrix (`FS-109`, `FS-150`)

- **Laravel 11 (`^11.0`) on PHP `8.2.37`** (`php:8.2-cli` Docker): `composer require devravik/laravel-fastsearch:@dev`, `fastsearch:install`, `migrate`, `fastsearch:doctor` passed (`Outbox table: present`, `Index dir writable: yes`).
- **Laravel 12 (`^12.0`) on PHP `8.3.38`** (`php:8.3-cli` Docker): `composer require devravik/laravel-fastsearch:@dev`, `fastsearch:install`, `migrate`, `fastsearch:doctor` passed.
- **Laravel 13 (`^13.0`) on PHP `8.5.4`** (Host): full lifecycle (`fastsearch:install --binary=... --sha256=...`, `migrate`, `fastsearch:start`, `fastsearch:doctor`, `fastsearch:status`, `fastsearch:stop`) passed.

## 2. Database Integration Matrix (`FS-092`, `FS-150`)

- **Oracle MySQL `8.0.41`** (`mysql:8.0.41` Docker): `MySqlIntegrationTest` (`23` assertions) passed.
- **Oracle MySQL `8.4.4`** (`mysql:8.4.4` Docker): `MySqlIntegrationTest` (`23` assertions) passed, including InnoDB rollback isolation, outbox sync, and `FSS1` v2 `fastsearch:verify`.
- **SQLite `:memory:` & `3.46.1`**: Full 61-test PHPUnit suite (`468` assertions, `0` skips) passed with `libfastsearch.so` FFI enabled.

## 3. Reliability, Fault Injection & Constrained Residency

- **256 MiB Cgroup v2 Limit (`FS-129`)**: `1,000,000` documents indexed, committed, and searched inside `systemd-run --user --scope` (`MemoryMax=256M`, `MemoryHigh=192M`, `--memory-budget-mb 32`, `ext4`), keeping `RssAnon` at `1.52–3.86 MiB` and `cgroup memory.peak` at `192.75 MiB` with `parity_ok: true`.
- **10,000,000-Record Scale (`FS-130`)**: `3.42 GiB` segment on `ext4`, restart persistence verified (`cold_search_ms: 974.95 ms`), `parity_ok: true`, and complete temp cleanup.
- **Temp Disk Exhaustion (`FS-141`)**: Verified `--max-temp-mb 1` returns `TEMP_LIMIT_EXCEEDED` cleanly while preserving the prior committed generation.
- **Interrupted Builds, Outages & Soak (`FS-111`–`FS-113`, `FS-146`–`FS-147`)**: Verified outbox recovery after daemon outages, uncommitted `.tmp` cleanup on shutdown, async `commitAsync`/`compactAsync` + `jobStatus`/`waitForJob`, and 20-cycle upsert/delete/compact/restart soak (`fs113_soak.json`).
