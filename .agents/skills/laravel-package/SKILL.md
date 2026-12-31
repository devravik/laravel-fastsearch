---
name: laravel-package
description: Implement and review Laravel FastSearch package functionality, Composer configuration, service providers, Eloquent traits, query scopes, Artisan commands, Laravel Scout integration, configuration, migrations and package tests using version-matched Laravel documentation.
---

# Laravel Package Engineering

## Objective

Build idiomatic, maintainable Laravel package code that integrates into existing applications without requiring unnecessary application changes.

## Documentation Workflow

Before introducing or modifying a Laravel API:

1. Inspect `composer.json` and `composer.lock`.
2. Determine the supported and installed versions (project target: PHP `8.2+`; Laravel `11.x`, `12.x`, `13.x`).
3. Use Laravel Boost Search Docs when available in the development/test fixture (`php artisan boost:mcp`).
4. Read the official version-matched documentation.
5. Inspect installed framework source in `vendor/` if behavior is unclear.
6. Verify with a focused integration test.

Do not rely on remembered APIs when framework behavior or version compatibility is uncertain.

## PHP 8.2+ & Laravel 11–13 Compatibility Policy

Shared package runtime code must remain compatible with PHP 8.2+ and Laravel 11, 12, and 13:

- Allowed: `readonly` classes and properties, `enum`, constructor property promotion, attributes, union and intersection types, `match` expressions, null-safe operator `?->`, strict typing.
- Disallowed in shared runtime code: PHP 8.3+-only syntax (such as typed class constants) and legacy compatibility code for Laravel versions below 11.
- Maintain one shared Laravel implementation; avoid unnecessary version-specific abstractions.
- Laravel 11 and PHP 8.2 are legacy compatibility targets as of January 2027; recommend newer supported environments for production.

## Official References

- https://laravel.com/docs
- https://laravel.com/docs/12.x/packages (replace `12.x` with the targeted Laravel version, e.g. `11.x`, `12.x`, `13.x`)
- https://laravel.com/docs/12.x/eloquent
- https://laravel.com/docs/12.x/queries
- https://laravel.com/docs/12.x/scout
- https://laravel.com/docs/12.x/testing
- https://github.com/orchestral/testbench
- https://getcomposer.org/doc/

## Package Design

- Use PSR-4 autoloading (`DevRavik\FastSearch\`).
- Use package discovery for service providers in `composer.json`.
- Register container bindings during `register()`.
- Perform framework integration during `boot()`.
- Keep framework integration separate from engine logic.
- Use published configuration for user customization.
- Do not read environment variables outside configuration files unless a documented exception is necessary.
- Avoid requiring a complete Laravel application inside the package source.
- Keep development-only dependencies (including `laravel/boost` and `orchestra/testbench`) out of runtime `require` dependencies.

## Eloquent Integration

Prefer supported query-builder APIs and model scopes. Avoid:

- Monkey-patching Laravel internals.
- Replacing Eloquent globally.
- Modifying vendor files.
- Accessing private framework properties.
- Depending on undocumented builder internals.
- Overriding standard model behavior unnecessarily.

If Eloquent internals are required, document the compatibility risk in `docs/compatibility.md` and add version-specific tests.

## Package Testing

Use Orchestra Testbench or the project's existing Laravel package-testing infrastructure. Test:

- Package discovery.
- Service-provider registration.
- Configuration publishing and caching.
- Container resolution.
- Eloquent model integration.
- Artisan commands.
- SQL fallback.
- Laravel version compatibility across supported targets.

Use real MySQL 8.x integration tests where database semantics matter. SQLite is not a substitute for MySQL collation, transaction, or full-text behavior.

## Completion

Run applicable tests, formatting, and static analysis. Document Laravel versions actually tested. Do not claim support for untested framework versions.
