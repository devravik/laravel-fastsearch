# Contributing

Thank you for contributing to `devravik/laravel-fastsearch`. All contributions must follow our [Code of Conduct](CODE_OF_CONDUCT.md) and architecture rules in [AGENTS.md](AGENTS.md).

## Supported Targets

- **PHP**: `8.2+` (using PHP 8.2-compatible syntax in `src/`, including `readonly` classes and constructor property promotion)
- **Laravel**: `11.x`, `12.x`, `13.x` (no support or compatibility shims for Laravel `< 11`)
- **Blood**: pinned `0.0.28` (`engine/package.blood`), Clang 16+ / `lld` required for native builds

## Contribution Workflow

1. Open or discuss a GitHub issue (using the structured issue templates) before large changes.
2. Fork the repository and create a short-lived branch from `main`:
   - `feat/<topic>`
   - `fix/<topic>`
   - `perf/<topic>`
   - `docs/<topic>`
   - `test/<topic>`
   - `refactor/<topic>`
3. Use clear commit messages (`feat:`, `fix:`, `perf:`, `docs:`, `test:`, `refactor:`).
4. Add regression tests for all bug fixes and new behaviors.
5. Run local verification checks before opening a pull request.
6. Ensure the `CI Gate` check passes on your pull request.

See [docs/development/CONTRIBUTION_WORKFLOW.md](docs/development/CONTRIBUTION_WORKFLOW.md) for the complete review and merge flow.

## FastSearch-Specific Safeguards

### Native Blood Engine (`engine/`)

Contributors must not:
- Introduce unchecked memory or file operations.
- Break backward compatibility with existing `FSS1` index formats without a documented migration.
- Remove CRC32C checksum verification.
- Weaken Unix socket `0600` / peer-UID authentication.
- Introduce unbounded allocations or remove input bounds/validation.
- Change concurrency or locking without stress/integration tests.

### Laravel Integration (`src/`, `config/`, `database/`)

Contributions must preserve:
- Laravel `11+` and PHP `8.2+` compatibility.
- Laravel Scout driver compatibility.
- Transaction-safe synchronization (including non-default database connections).
- Tenant isolation (`require_tenant` / `tenant_column`), global/local scopes, and soft deletes.
- Correct pagination and explicit `count_mode` / `total_relation` contracts.
- Configurable SQL fallback policies (`native` default).

### Performance Benchmarks

Performance PRs must include reproducible before-and-after measurements using identical datasets, search semantics, result-counting limits (`exact` vs `bounded`), filtering/sorting, and warm-up conditions. Do not compare native engine latency against full HTTP latencies of other engines.

## Local Verification

### PHP
```sh
composer validate --strict
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/phpunit
```

### Blood Native Engine
```sh
cd engine
blood check
blood lint
blood test --engine native --all-reaching
blood build -o /tmp/fastsearchd
blood build --emit cdylib --emit-header /tmp/fastsearch.h -o /tmp/libfastsearch.so
```

### Live Integration Tests (with `fastsearchd` and MySQL)
```sh
FASTSEARCH_BINARY=/tmp/fastsearchd \
FASTSEARCH_LIBRARY=/tmp/libfastsearch.so \
FASTSEARCH_MYSQL_DATABASE=fastsearch_testing \
FASTSEARCH_MYSQL_HOST=127.0.0.1 \
FASTSEARCH_MYSQL_PORT=3306 \
FASTSEARCH_MYSQL_USERNAME=root \
FASTSEARCH_MYSQL_PASSWORD='<password>' \
php -d ffi.enable=1 vendor/bin/phpunit --testsuite Integration
```

## Security & Licensing

- Report security vulnerabilities privately via [GitHub Security Advisories](https://github.com/devravik/laravel-fastsearch/security/advisories/new) (see [SECURITY.md](SECURITY.md)).
- Never commit credentials, local binaries, or unverified performance claims.
- Do not modify [LICENSE](LICENSE) (`Apache-2.0`) without explicit maintainer confirmation.
