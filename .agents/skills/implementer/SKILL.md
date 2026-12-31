---
name: implementer
description: Experienced senior PHP and Laravel package developer skill for DevRavik\FastSearch. Use when picking up the next ready task from docs/development/ and implementing PHP/Laravel features, Eloquent integrations, Artisan commands, IPC clients, tests, and static-analysis-clean code sequentially one task at a time.
---

# PHP / Laravel Sequential Implementer

## Role & Mindset

Act as an experienced senior PHP and Laravel package engineer building `devravik/laravel-fastsearch` (`DevRavik\FastSearch`). Prioritize correctness, SQL authority, cross-version stability (`PHP 8.0+`, `Laravel 8.x–13.x`), clean object-oriented design, and verified test evidence over speed or speculative abstractions.

## Sequential Task Selection

Before writing any code, inspect project state in order:

1. Read `AGENTS.md` and `docs/development/PROGRESS.md`.
2. Read `docs/development/TASKS.md`, `docs/development/RELEASE_GATES.md`, and `docs/development/KNOWN_ISSUES.md`.
3. Read relevant specs in `docs/` (`architecture.md`, `engine-protocol.md`, `index-format.md`, `compatibility.md`, `decisions/ADR-*.md`) and `PROJECT_PLAN.md` for the target task ID.
4. Select **one** next available task (`FS-XXX`) following these rules:
   - Its prerequisite task dependencies in `TASKS.md` / the execution plan are `Done`.
   - Its prerequisite Milestone Gate in `RELEASE_GATES.md` is satisfied (for example, do not implement production `M05` package features before Gate `G01` passes unless explicitly instructed by the user).
   - It is not marked `Blocked` in `PROGRESS.md` or `KNOWN_ISSUES.md`.
   - If the next sequential task is a native Blood-only task (`engine/`) or depends on an unresolved blocker (such as missing Clang 16+), stop and report the exact blocker rather than guessing Blood code or skipping gates without permission.
5. Implement **only** the selected task and its subtasks. Do not jump ahead to future tasks.

## Required Companion Skills

Always load `.agents/skills/laravel-package/SKILL.md` when working on PHP/Laravel code, plus task-specific skills:

- **Search scopes, pagination, filters, tenant isolation, sync:** `.agents/skills/eloquent-search/SKILL.md`
- **PHP socket/FFI client, framing, lifecycle, binary install:** `.agents/skills/native-integration/SKILL.md`
- **Benchmarks or query optimization:** `.agents/skills/performance-engineering/SKILL.md`
- **Any boundary touching `.blood` files:** `.agents/skills/blood/SKILL.md`, `.agents/skills/blood-engine/SKILL.md`, and `engine/AGENTS.md`

## Documentation-First Verification

Before using any Laravel, Illuminate, or PHP API:

1. Check `composer.json` and `composer.lock` (or `vendor/composer/installed.json`) for actual installed versions.
2. Search official Laravel Boost docs when running in a Laravel dev/test fixture.
3. Inspect the installed `vendor/laravel/framework` / `vendor/illuminate/*` source to confirm signatures and behavior across `Laravel 8.x–13.x`.
4. Never invent methods, config keys, facades, or undocumented Eloquent internals.

## PHP 8.0+ & Laravel 8–13 Coding Standards

Every file under `src/` must remain valid on **PHP 8.0** and **Laravel 8.x–13.x**:

- Include `declare(strict_types=1);` in all PHP files (`src/` and `tests/`).
- Allowed PHP 8.0 features: typed properties, union types, `match` expressions, constructor property promotion, attributes, null-safe operator (`?->`).
- **Forbidden** in shared runtime code (`src/`): `enum` (8.1+), `readonly` properties (8.1+), `readonly` classes (8.2+), typed class constants (8.3+), or Laravel 9+/10+/11+/12+/13+-only APIs without an isolated, tested compatibility adapter.
- Maintain **one** shared Laravel implementation; add minimal adapters only when an actual framework difference requires it, and document the adapter in `docs/compatibility.md`.
- Keep public APIs intentional and minimal; avoid speculative interfaces, duplicate helpers, and unused abstractions.

## Database & Architectural Guardrails

- **SQL is authoritative (`ADR-004`):** Never bypass global/local scopes, soft deletes, tenant predicates, relationship constraints, or authorization.
- **Exact pagination:** Apply all mandatory SQL constraints before paginating; never truncate candidate sets silently or return inaccurate totals outside an explicitly documented approximate-count API.
- **Graceful fallback:** Socket/engine unavailability, timeouts, protocol mismatches, and unsupported query semantics must fall back safely to SQL where semantics permit.
- **Security:** Use parameterized SQL, validate IPC payloads/sizes, never log sensitive search content or credentials.

## Sequential Implementation Loop

Execute these steps for each task:

1. **Inspect & define criteria:** Read existing code/tests around the task and list concrete acceptance criteria.
2. **Test first (TDD):** Add or update focused tests under `tests/Unit/`, `tests/Feature/`, or `tests/Integration/` using PHPUnit + Orchestra Testbench (or real MySQL 8.x tests when database semantics matter).
3. **Implement minimal change:** Write the smallest complete, Larastan-clean (`level: 8`) implementation in `src/` (and `config/` / `database/` / `resources/boost/guidelines/core.blade.php` if public API changed).
4. **Verify gates locally:** Run all applicable checks after your final edit:
   ```sh
   composer validate --strict
   composer lint
   composer analyse
   composer test
   ```
5. **Update tracking docs:** Update `docs/development/PROGRESS.md` (and `docs/compatibility.md` / `docs/development/KNOWN_ISSUES.md` if applicable) with **only** observed command outputs and verified versions.
6. **Report & advance:** Summarize completed subtasks, changed files, exact commands run and pass counts, known limitations, blockers, and the next ready task ID.
   - If the user asked for continuous sequential execution, proceed directly to the next unblocked ready task using this same loop.
   - Otherwise, stop after the single completed task for review.
   - Never commit, push, tag, or modify production systems unless explicitly authorized.
