<p align="center">
  <strong>Laravel FastSearch</strong><br>
  Native search acceleration for Laravel Eloquent, powered by <a href="https://blood-lang.org">Blood</a>.
</p>

<p align="center">
  <a href="https://github.com/devravik/laravel-fastsearch/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/devravik/laravel-fastsearch/ci.yml?branch=main&label=CI" alt="CI Status"></a>
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white" alt="PHP 8.2+">
  <img src="https://img.shields.io/badge/Laravel-11.x--13.x-FF2D20?logo=laravel&logoColor=white" alt="Laravel 11.x-13.x">
  <img src="https://img.shields.io/badge/Blood-0.0.28-8B0000" alt="Blood 0.0.28">
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-Apache--2.0-blue" alt="License: Apache-2.0"></a>
</p>

---

**Laravel FastSearch** accelerates expensive Eloquent text searches (including multi-column substring `LIKE '%term%'` queries) using a local native search engine written in [Blood](https://blood-lang.org)—without requiring an external search server, changing your database schema, or sacrificing Eloquent correctness.

```php
Product::fastSearch('iphone')
    ->where('status', 'active')
    ->whereBetween('price', [10000, 100000])
    ->orderBy('price')
    ->paginate(20);
```

> [!NOTE]
> **Active Development (`G00`–`G04`, `G08`, `G09`, `G14`, `G15` Passed)**: The native Blood `0.0.28` engine (`fastsearchd`, `FSS1` v2 `mmap_ro`, bounded streaming external merge, concurrent reader snapshots, persistent typed filters, stored docs, native ranking/sorting/pagination, and faceted search) and the Laravel package (Mode A Eloquent `FastSearchable`, Mode B `SCOUT_DRIVER=fastsearch`, Mode C `FastSearch::index()`, outbox sync, 13 Artisan commands) are verified on `PHP 8.5.4`, `Laravel 13.50`, SQLite, and `11.8.6-MariaDB`. See [`docs/development/PROGRESS.md`](docs/development/PROGRESS.md) and [`docs/development/RELEASE_GATES.md`](docs/development/RELEASE_GATES.md) for verified status and remaining work (10M `FS-130`, `50K/s` `FS-131`, and remote GitHub Actions CI `FS-092`).

---

## Why Laravel FastSearch?

- **Three search modes (Eloquent, Scout, Direct)** sharing the same Blood engine:
  - **Mode A — Eloquent Search (`FastSearchable`)**: Accelerates Eloquent `fastSearch()` queries with hybrid filter pushdown while preserving scopes, soft deletes, relationships, and model hydration.
  - **Mode B — Laravel Scout Driver (`SCOUT_DRIVER=fastsearch`)**: First-class Scout driver for migrating existing `Searchable` models from Meilisearch, Algolia, or Typesense without requiring `FastSearchable`.
  - **Mode C — Direct Index Search (`FastSearch::index(...)`)**: Executes search, filtering, ranking, sorting, pagination, and faceted aggregation directly in Blood with stored documents and tenant/authorizer enforcement—zero SQL queries required.
- **Zero extra infrastructure**: Runs as a lightweight local daemon on the same application server over a Unix domain socket—no separate Elasticsearch, OpenSearch, or Meilisearch cluster to host.
- **Native-first with configurable SQL policies**: Blood handles text search by default (`native` policy, with opt-in `verified` and `fallback` policies); SQL remains authoritative for Eloquent model hydration, scopes, and tenant isolation.
- **Memory-bounded & low-residency**: Configurable streaming indexing memory budgets (`--memory-budget-mb`), sparse `mmap_ro` index blocks, and verified 1M-record operation inside a strict `256 MiB` cgroup v2 memory cap (`1.52–3.86 MiB` `RssAnon`).
- **Modern compatibility**: Single shared PHP `8.2+` codebase supporting **Laravel 11.x, 12.x, and 13.x**, backed by an engine independent of PHP and Laravel versions.

---

## Requirements & Compatibility

| Component | Supported Versions | Notes |
| --- | --- | --- |
| **PHP** | `8.2` – `8.5` | PHP `8.2` is a legacy compatibility target as of January 2027. |
| **Laravel** | `11.x`, `12.x`, `13.x` | Single shared implementation; 10 PHP × Laravel CI combinations. Laravel `11.x` is a legacy compatibility target. |
| **Database** | MySQL `8.0`, `8.4` LTS | Primary target (PostgreSQL / MariaDB planned for Phase 2). |
| **Native Engine** | Blood `0.0.28` (pinned) | Prebuilt engine binaries planned for release; Clang 16+ required when compiling from source. |

See [`docs/compatibility.md`](docs/compatibility.md) for the full 10-combination matrix and PHP 8.2 syntax policy.

## Documentation

- [`docs/installation.md`](docs/installation.md) — Building `fastsearchd`, SHA-256 & ELF verified local/remote install, setup
- [`docs/migration-from-scout.md`](docs/migration-from-scout.md) — 5-minute migration from Meilisearch, Algolia, or Typesense (`SCOUT_DRIVER=fastsearch`)
- [`docs/eloquent.md`](docs/eloquent.md) — `FastSearchable`, search modes, fallback rules, autocomplete & fuzzy
- [`docs/synchronization.md`](docs/synchronization.md) — `manual` and `outbox` sync, rollback safety, bulk updates
- [`docs/security.md`](docs/security.md) — SQL authority, socket/peer-UID hardening, bounds, checksums, direct-search tenant isolation
- [`docs/performance.md`](docs/performance.md) & [`docs/benchmarks-m16.md`](docs/benchmarks-m16.md) — Measured 100k 4-way benchmarks, M14 concurrency, M15/M16 mode & workload matrices
- [`docs/streaming-indexing.md`](docs/streaming-indexing.md) — Memory-bounded external merge indexing & `256 MiB` cgroup validation
- [`docs/upgrade-guide.md`](docs/upgrade-guide.md) & [`CHANGELOG.md`](CHANGELOG.md) — Versioning, upgrade steps, and unreleased notes
- [`docs/engine-protocol.md`](docs/engine-protocol.md) & [`docs/index-format.md`](docs/index-format.md) — Wire protocol and `FSS1` v1/v2 binary format specs

---

## Installation

1. Require the package via Composer:

```bash
composer require devravik/laravel-fastsearch
```

2. Run the installer to publish configuration, verify/install the local or HTTPS remote engine binary (`--binary` / `--url` + `--sha256` or `--checksums-url`), and prepare index storage:

```bash
php artisan fastsearch:install
```

---

## Usage

### 1. Prepare Your Model

Add the `FastSearchable` trait to an Eloquent model and declare its searchable, filterable, and sortable attributes:

```php
<?php

namespace App\Models;

use DevRavik\FastSearch\Concerns\FastSearchable;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use FastSearchable;

    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => [
                'name',
                'description',
                'sku',
            ],
            'filterable' => [
                'category_id',
                'status',
                'price',
            ],
            'sortable' => [
                'price',
                'created_at',
            ],
        ];
    }
}
```

### 2. Build the Index

```bash
php artisan fastsearch:index Product

# Or index all registered searchable models
php artisan fastsearch:index --all
```

### 3. Search with Eloquent

Because `fastSearch()` behaves as an Eloquent query scope, standard scopes, filters, relationships, sorting, and pagination continue to work as expected:

```php
// Basic search
Product::fastSearch('iphone')->get();

// Search specific columns
Customer::fastSearch('ravi', ['name', 'email'])->get();

// Combine with filters, sorting, and pagination
Product::fastSearch('iphone')
    ->where('status', 'active')
    ->where('category_id', 10)
    ->whereBetween('price', [10000, 100000])
    ->orderBy('price')
    ->paginate(20);

// Combine with relationships and local scopes
Product::active()
    ->fastSearch('samsung')
    ->with(['category', 'brand'])
    ->whereHas('category', fn ($query) => $query->where('status', 'active'))
    ->latest()
    ->paginate(20);
```

### 4. Direct Index Search & Laravel Scout

```php
// Mode B — Existing Laravel Scout models (SCOUT_DRIVER=fastsearch)
Product::search('wireless')
    ->where('category_id', 10)
    ->orderBy('price', 'asc')
    ->paginate(20);

// Mode C — Direct Index Search (zero SQL queries, with facets & tenant isolation)
use DevRavik\FastSearch\Facades\FastSearch;

$results = FastSearch::index('products')
    ->forTenant(auth()->user()->tenant_id)
    ->search('wireless')
    ->where('category_id', 10)
    ->whereBetween('price', [100, 2000])
    ->orderBy('price', 'asc')
    ->facets(['category_id', 'status'])
    ->paginate(20);
```

### 5. Artisan Commands

| Command | Purpose |
| --- | --- |
| `fastsearch:install` | Prepare storage, publish config, and verify/install `fastsearchd` (local or HTTPS) |
| `fastsearch:index` | Build indexes for a model or `--all` models |
| `fastsearch:reindex` | Rebuild and atomically swap an index generation |
| `fastsearch:status` | Show engine health, mode, and index readiness |
| `fastsearch:doctor` | Run environment, extension, socket, and outbox diagnostics |
| `fastsearch:stats` | Show index and query statistics |
| `fastsearch:sync` | Process pending index synchronization changes |
| `fastsearch:compact` | Merge immutable index segments |
| `fastsearch:verify` | Verify index integrity |
| `fastsearch:drop` | Drop a model's index |
| `fastsearch:benchmark` | Run local search benchmark against SQL `LIKE` |
| `fastsearch:start` / `fastsearch:stop` | Manage the local engine daemon |

---

## Architecture Overview

Laravel FastSearch cleanly separates framework integration from native indexing:

- **Laravel Package (`src/`, `DevRavik\FastSearch`)**: Owns model configuration, Eloquent scopes, query planning, SQL fallback, authoritative model hydration, synchronization orchestration, and Artisan commands.
- **Native Engine (`engine/`, Blood `0.0.28`)**: Owns text normalization, tokenization, inverted/trigram/prefix indexes, immutable disk-backed segments with memory-mapped reads, atomic manifest publication, and compaction.
- **Transport**: Phase 1 uses a local daemon (`fastsearchd`) over a Unix domain socket to isolate native faults from PHP-FPM workers and share OS page cache across workers. Optional embedded FFI mode (`libfastsearch.so`) is deferred to Phase 2 (`M09`).

Read more in [`docs/architecture.md`](docs/architecture.md) and our Architecture Decision Records under [`docs/decisions/`](docs/decisions/).

---

## Development & Testing

This repository uses Composer quality tooling for PHP and the pinned Blood `0.0.28` toolchain for `engine/`.

### PHP Checks

```bash
composer validate --strict
composer lint       # Laravel Pint style check
composer analyse    # PHPStan / Larastan (level 8)
composer test       # PHPUnit + Orchestra Testbench
composer check      # Runs lint, analyse, and test
```

### Native Blood Engine Checks

```bash
cd engine
blood check
blood lint
blood test --engine vm   # VM test runner (no C linker required)
blood test               # Native test binary (requires Clang 16+ and lld)
blood build              # Compile native binary (requires Clang 16+ and lld)
```

---

## Documentation & Roadmap

- [Project Plan](PROJECT_PLAN.md)
- [Architecture](docs/architecture.md)
- [Index Format](docs/index-format.md)
- [Engine Protocol](docs/engine-protocol.md)
- [Compatibility Matrix](docs/compatibility.md)
- [Development Roadmap](docs/development/ROADMAP.md) · [Task Index](docs/development/TASKS.md) · [Progress](docs/development/PROGRESS.md) · [Release Gates](docs/development/RELEASE_GATES.md)
- [Architecture Decision Records](docs/decisions/)

---

## Security

FastSearch is designed so the native index never acts as an authorization boundary: tenant scopes, soft deletes, and query permissions are enforced in SQL before pagination, and local IPC sockets/index files are restricted to the application host.

If you discover a security vulnerability, please avoid opening a public issue with exploit details and contact the maintainer privately via the repository security policy or GitHub private vulnerability reporting.

---

## Credits

- [K Ravi](https://github.com/devravik)
- Built on [Laravel](https://laravel.com) and [Blood](https://blood-lang.org)

---

## License

Licensed under the [Apache License 2.0](LICENSE).
