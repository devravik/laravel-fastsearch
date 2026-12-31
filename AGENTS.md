# Laravel FastSearch - Agent Instructions

## Project Identity

- Package: `devravik/laravel-fastsearch`
- Repository: https://github.com/devravik/laravel-fastsearch
- PHP namespace: `DevRavik\FastSearch`
- Native engine language: Blood (pinned toolchain: `0.0.28`)
- License: Apache-2.0
- Primary integration: Laravel Eloquent (targeting PHP 8.2+ and Laravel 11.x, 12.x, and 13.x)
- Primary database: MySQL 8.0 and 8.4

FastSearch is a native search acceleration package for existing Laravel applications. It is not a replacement for Eloquent or a general-purpose SQL database.

## Framework Compatibility

- Support Laravel 11, 12 and 13.
- Require PHP 8.2 or newer.
- Use PHP 8.2-compatible syntax in shared runtime code.
- Verify framework APIs against supported Laravel versions.
- Prefer public, documented framework APIs.
- Avoid unnecessary version-specific abstractions.
- Do not support Laravel versions below 11.
- Do not add legacy compatibility code.
- Run the complete compatibility matrix before releases.
- Add support for future Laravel releases only after testing.
- Distinguish package compatibility from upstream framework and PHP security support.

Laravel 11 and PHP 8.2 are legacy compatibility targets from a security-support perspective as of January 2027; newer supported environments should be recommended for production.

## Primary Objectives

1. Improve search performance on large database tables.
2. Minimize developer integration effort.
3. Avoid requiring additional machines.
4. Preserve normal Eloquent behavior.
5. Keep memory and CPU consumption low.
6. Maintain correctness, durability, and tenant isolation.
7. Provide measurable and reproducible performance gains.

## Instruction Hierarchy

Before implementing any task:

1. Read this file.
2. Read applicable nested `AGENTS.md` files (such as `engine/AGENTS.md`).
3. Read `PROJECT_PLAN.md` when available.
4. Read relevant architecture documents under `docs/`.
5. Load the relevant project skills.
6. Inspect existing implementation and tests.
7. Verify framework and language APIs against installed toolchains and packages.

Do not implement functionality merely because it appears in a roadmap. Work on the explicitly requested task.

## Required Skills

Load skills according to the task:

- Official Blood language & compiler skill (pinned `0.0.28`): `.agents/skills/blood/SKILL.md`
- Sequential PHP/Laravel task implementer: `.agents/skills/implementer/SKILL.md`
- Laravel package development: `.agents/skills/laravel-package/SKILL.md`
- Blood native engine development: `.agents/skills/blood-engine/SKILL.md`
- Search and Eloquent correctness: `.agents/skills/eloquent-search/SKILL.md`
- PHP and Blood interoperability: `.agents/skills/native-integration/SKILL.md`
- Optimization and benchmarking: `.agents/skills/performance-engineering/SKILL.md`

Use multiple applicable skills when necessary.

## Documentation-First Policy

Never invent an API, package, compiler flag, framework method, configuration option, or language construct.

### Laravel

Determine the actual installed versions from `composer.json`, `composer.lock`, and installed package metadata.

When introducing or changing Laravel functionality:

1. Search official Laravel Boost documentation if available.
2. Read official documentation for the targeted version.
3. Inspect installed framework source where necessary.
4. Verify behavior through integration tests.

Use PHP 8.2-compatible syntax and public APIs verified against Laravel 11, 12, and 13. Do not add legacy compatibility code for Laravel versions below 11.

Official sources:

- https://laravel.com/docs
- https://github.com/laravel/framework
- https://github.com/laravel/boost
- https://github.com/laravel/scout
- https://github.com/orchestral/testbench
- https://www.php.net/manual/en/
- https://getcomposer.org/doc/

### Blood

Blood is pre-alpha and its APIs may change substantially. Determine the installed compiler version (`blood --version`, e.g., `~/.blood/bin/blood --version`) and the toolchain pin before writing native code. Use the pinned official Blood skill (`.agents/skills/blood/SKILL.md`) and offline compiler guides (`blood guide <topic>`) matching the pinned version.

Official sources:

- https://blood-lang.org
- https://github.com/anomalyco/blood
- https://github.com/anomalyco/blood/releases

Use compiler introspection (`blood map --sig`, `blood show --docs`, `blood pkg search`) and existing package discovery before implementing reusable helpers. Never translate Rust, Go, Zig, or C++ syntax into Blood without verifying the actual language constructs. Do not upgrade the pinned compiler automatically.

## Architecture Boundaries

The Laravel package owns:

- Model configuration.
- Eloquent integration.
- Database access.
- Query planning.
- SQL fallback.
- Model hydration.
- Synchronization orchestration.
- Artisan commands.

The Blood engine owns:

- Text normalization and tokenization.
- Search index construction.
- Posting lists.
- Trigram and prefix indexes.
- Search execution.
- Candidate selection.
- Index persistence and compaction.
- Native resource management.

The engine must not depend on Laravel or PHP. The engine does not have authority to bypass database permissions, model scopes, or application authorization.

## Database Correctness

The SQL database is the authoritative source of records. The native index is derived, disposable, and rebuildable.

Preserve:

- Global scopes.
- Local scopes.
- Soft deletes.
- Tenant boundaries.
- Relationships.
- SQL filtering.
- Ordering.
- Pagination.
- Authorization constraints.

Never paginate an incomplete candidate set and claim the results represent complete SQL query results. Never return inaccurate counts without an explicit contract identifying them as approximate. Unsupported queries must use SQL fallback or return an explicitly documented unsupported-operation error. An index must not silently omit valid records when claiming equivalent SQL search semantics.

## Synchronization

Do not assume model observers capture all writes. Account for:

- Transaction commits and rollbacks.
- Bulk updates.
- Direct SQL writes.
- Deletes and soft deletes.
- Duplicate events.
- Out-of-order processing.
- Native engine crashes.
- Index staleness.

Do not claim strong consistency unless it has been implemented and verified.

## Engineering Quality

- Prefer simple, idiomatic implementation.
- Reuse existing code and supported dependencies.
- Search the repository before adding new abstractions.
- Avoid duplicate implementations.
- Avoid speculative interfaces.
- Avoid unnecessary wrappers and factories.
- Keep public APIs intentional.
- Remove dead and unreachable code.
- Avoid placeholder production implementations.
- Do not leave TODOs instead of completing requested work.

Do not rewrite unrelated functionality.

## Security

- Never bypass database authorization.
- Never expose cross-tenant search data or metadata.
- Use parameterized SQL.
- Validate native inputs and index metadata.
- Bound query sizes, candidate sets, and allocations.
- Protect local index files and IPC endpoints.
- Verify downloaded native binaries.
- Do not log secrets or sensitive search content.

Do not introduce unaudited cryptographic implementations for production use (Blood's `std.crypto`, `std.hash` BLAKE3, and crypto/TLS packages are marked unaudited in `0.0.28`).

## Mandatory Development Workflow

1. Inspect.
2. Identify constraints.
3. Verify documentation.
4. Define expected behavior.
5. Add or update tests.
6. Implement the smallest complete change.
7. Run relevant checks.
8. Review correctness, complexity, and resource usage.
9. Report actual results and remaining limitations.

## Development Gates

Treat verification as explicit gates before marking work complete:

1. **Documentation gate**: All introduced Laravel, PHP, and Blood APIs are verified against the installed/pinned versions.
2. **Implementation gate**: No duplicate code, unnecessary abstractions, fabricated APIs, or incomplete placeholder implementations.
3. **Correctness gate**: Native search results satisfy documented semantics, SQL constraints, soft deletes, and tenant isolation.
4. **Testing gate**: Actual compilation, unit tests, integration tests, and relevant failure scenarios pass.
5. **Performance gate**: Any claimed speed or memory improvement is supported by reproducible measurements.
6. **Release gate**: Documentation, binary compatibility, installation, fallback, and recovery are verified.

## Performance Policy

Performance claims require measurements. Do not invent throughput, latency, memory usage, or benchmark results. Do not optimize based solely on assumptions.

Compare equivalent workloads using identical:

- Datasets.
- Search semantics.
- Hardware.
- Concurrency.
- Result sizes.
- Cache conditions.

Measure native engine performance separately from complete Laravel request performance. Correctness must not be sacrificed for benchmark scores.

## Validation

Use commands actually defined by the repository.

- For PHP, verify applicable Composer scripts, tests, formatting, and static analysis.
- For Blood, use the pinned compiler's supported checking, testing, linting, and build commands (`blood check`, `blood test`, `blood lint`, `blood build`).

Never claim checks have passed unless they were executed.

## Definition of Done

A task is complete only when:

- Requested behavior is implemented.
- Relevant APIs have been verified.
- New behavior is tested.
- Existing behavior is preserved.
- Security constraints are satisfied.
- Applicable checks pass.
- Documentation reflects public behavior.
- Known limitations are disclosed.

Do not commit, push, publish, tag releases, or modify production systems unless explicitly authorized.
