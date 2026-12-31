# Contributing

Thank you for contributing to `devravik/laravel-fastsearch`.

## Supported Targets

- **PHP**: `8.2+` (using PHP 8.2-compatible syntax in `src/`, including `readonly` classes and constructor property promotion)
- **Laravel**: `11.x`, `12.x`, `13.x` (no support or compatibility shims for Laravel `< 11`)
- **Blood**: pinned `0.0.28` (`engine/package.blood`), Clang 16+ / `lld` required for native builds

## Local Verification

Before opening a pull request, run:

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

### Live Integration Tests (Optional)
```sh
FASTSEARCH_BINARY=/tmp/fastsearchd \
FASTSEARCH_MYSQL_DATABASE=fastsearch_testing \
FASTSEARCH_MYSQL_HOST=127.0.0.1 \
FASTSEARCH_MYSQL_PORT=3306 \
FASTSEARCH_MYSQL_USERNAME=root \
FASTSEARCH_MYSQL_PASSWORD='<password>' \
vendor/bin/phpunit --testsuite Integration
```

## Guidelines

- Follow `AGENTS.md` and `engine/AGENTS.md`.
- Keep SQL authoritative (`ADR-004`) and never bypass scopes, soft deletes, or tenant isolation.
- Never commit credentials, local binaries, or unverified performance claims.
- Do not modify `LICENSE` without explicit maintainer confirmation.
