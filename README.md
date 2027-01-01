# Laravel FastSearch

**High-performance native search for Laravel.**

FastSearch is a lightweight, self-hosted search engine powered by Blood. It integrates with Laravel Scout and Eloquent, providing fast full-text search, typo tolerance, filtering, sorting, pagination, and faceted search without requiring a separate search server.

```php
Product::search('iphone')
    ->where('category_id', 10)
    ->orderBy('price', 'asc')
    ->paginate(20);
```

---

## Why FastSearch?

- **Drop-in Laravel Scout driver**: Switch `SCOUT_DRIVER=fastsearch` and keep existing `Searchable` models and `Model::search()` queries.
- **No dedicated search server required**: Runs as a lightweight local `fastsearchd` daemon over Unix domain sockets (or optional embedded FFI).
- **Exact, prefix, substring, and typo-tolerant search**: Backed by disk-mapped inverted and trigram indexes.
- **Native filtering, ranking, sorting, pagination, and facets**: Execute filtered, sorted queries directly in the engine.
- **Direct Index Search with zero SQL queries**: Query stored documents directly via `FastSearch::index(...)`.
- **Eloquent integration**: Preserve global scopes, soft deletes, relationships, and tenant constraints with `FastSearchable`.
- **Memory-bounded indexing**: Configurable indexing memory budgets with streaming compaction and tested up to 10 million documents.
- **Open-source**: Licensed under Apache-2.0.

---

## Requirements

### Production Runtime Requirements

Prebuilt release binaries do **not** require Blood, Clang, or LLD.

| Component | Requirement | Notes |
| --- | --- | --- |
| PHP | `8.2+` | Compatible with your Laravel version (`8.3+` recommended) |
| PHP extensions | `mbstring` | Declared in `composer.json` (`composer check-platform-reqs`) |
| Unix domain sockets | `stream_socket_client()` (`unix://`) | Standard PHP stream transport (`ext-sockets` is not required) |
| Laravel | `11.x`, `12.x`, or `13.x` | Verified across `11`–`13` |
| Composer | `2.x` | Dependency management |
| Operating system | Linux | `x86_64` (`amd64`) and `aarch64` (`arm64`) |
| Database | MySQL `8.0` / `8.4` | Primary tested targets (SQLite & MariaDB also tested) |
| Native engine | `fastsearchd` | Package-compatible binary installed via `fastsearch:install` |
| Storage | Writable index, socket, and log paths | Under `storage/fastsearch` by default (socket path `<= 107` bytes) |

### Optional Requirements

| Requirement | Needed for |
| --- | --- |
| `laravel/scout` (`^10.0 \|\| ^11.0`) | Laravel Scout driver mode |
| `ext-posix` | Graceful `php artisan fastsearch:stop` via `posix_kill()` |
| `exec()` | Starting `fastsearchd` via `php artisan fastsearch:start` |
| `ext-ffi` | Optional embedded C ABI mode (`FASTSEARCH_ENGINE=ffi`) |
| Queue worker / `outbox` migration | Asynchronous Scout or transactional outbox synchronization |

### Building from Source (Contributors / Custom Builds)

Only required if you compile `fastsearchd` yourself instead of using a prebuilt binary:

- **Blood**: pinned `0.0.28`
- **Clang / LLD**: LLVM `16+` (`clang` and `lld`)
- **Git**

---

## Quick Start with Laravel Scout

### 1. Install the packages

```bash
composer require laravel/scout devravik/laravel-fastsearch
```

Publish Scout's configuration if you have not already done so:

```bash
php artisan vendor:publish --provider="Laravel\Scout\ScoutServiceProvider"
```

### 2. Install the native engine

```bash
php artisan fastsearch:install
```

The installer checks PHP/Laravel compatibility, detects your OS and CPU architecture, downloads the package-compatible `fastsearchd` binary, verifies its SHA-256 checksum and ELF64 architecture, prepares writable storage directories, publishes `config/fastsearch.php` (without overwriting existing config), starts the daemon, and verifies the IPC protocol handshake.

For air-gapped or CI environments:

```bash
# Read-only prerequisite validation
php artisan fastsearch:install --check

# Offline verified binary install without starting the daemon
php artisan fastsearch:install --binary=/path/to/fastsearchd --sha256=<64-char-hex> --no-start
```

### 3. Configure Scout

Set `SCOUT_DRIVER` in `.env`:

```dotenv
SCOUT_DRIVER=fastsearch
```

Clear cached configuration if needed:

```bash
php artisan config:clear
```

### 4. Make your model searchable

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

class Product extends Model
{
    use Searchable;

    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'sku' => $this->sku,
            'price' => $this->price,
            'category_id' => $this->category_id,
        ];
    }
}
```

### 5. Import existing records

For large tables (100K–10M+ records), use FastSearch's single-commit streaming importer:

```bash
php artisan fastsearch:import "App\Models\Product" --chunk=2000 --fresh
```

Standard Scout import (`php artisan scout:import "App\Models\Product"`) is also supported for smaller datasets.

### 6. Search

```php
$products = Product::search('iphone')
    ->where('category_id', 10)
    ->orderBy('price', 'asc')
    ->paginate(20);
```

---

## Migrating from Meilisearch, Algolia, or Typesense

If your application already uses Laravel Scout:

1. Install FastSearch and the native engine (`composer require devravik/laravel-fastsearch` and `php artisan fastsearch:install`).
2. Configure any indexable/filterable/sortable attributes needed by your queries.
3. Change `SCOUT_DRIVER=fastsearch` in `.env`.
4. Run `php artisan scout:import "App\Models\YourModel"`.
5. Run `php artisan fastsearch:doctor` to verify daemon health and protocol compatibility.

See [docs/migration-from-scout.md](docs/migration-from-scout.md) for detailed attribute mapping and provider-specific callback migration notes.

---

## Eloquent Search

For existing Eloquent queries where you want to keep global scopes, local scopes, soft deletes, relationships, and SQL constraints:

```php
use DevRavik\FastSearch\Concerns\FastSearchable;

class Product extends Model
{
    use FastSearchable;

    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => ['name', 'description', 'sku'],
            'filterable' => [
                'category_id' => 'integer',
                'status' => 'string',
                'price' => 'integer',
                'is_active' => 'boolean',
                'created_at' => 'datetime',
            ],
        ];
    }
}
```

```php
$products = Product::fastSearch('iphone')
    ->where('status', 'active')
    ->where('category_id', 10)
    ->with('brand')
    ->paginate(20);
```

Blood executes the text search and eligible indexed filters, while MySQL retrieves matching models and enforces remaining SQL constraints.

---

## Direct Index Search

Query stored native documents directly with zero SQL queries:

```php
use DevRavik\FastSearch\Facades\FastSearch;

$results = FastSearch::index('products')
    ->search('iphone')
    ->where('category_id', 10)
    ->whereBetween('price', [20000, 100000])
    ->orderBy('price', 'asc')
    ->maxTotalHits(1000)
    ->countBounded(1000)
    ->paginate(20);
```

See [docs/pagination-and-counting.md](docs/pagination-and-counting.md) for `countExact()`, `countBounded()`, `simplePaginate()`, `maxTotalHits()`, `totalRelation()` (`'eq'` vs `'gte'`), and performance tips (bounded mode, relevance ranking vs `orderBy`, and `fastsearch:compact`).

When multi-tenant enforcement is enabled (`FASTSEARCH_DIRECT_REQUIRE_TENANT=true`), direct index queries require an explicit tenant filter before returning hits, counts, or facets.

---

## Performance Benchmarks

Measured on a 1,000,000-record dataset comparing FastSearch (`fastsearchd`), `mysql:8.4.4` (`FULLTEXT` + B-tree), `meilisearch:v1.12.8`, and `typesense:27.1` (full methodology, hardware details, and both favorable and unfavorable results in [docs/benchmarks-m19.md](docs/benchmarks-m19.md)):

| Metric (1M documents) | FastSearch | MySQL 8.4.4 | Meilisearch v1.12.8 | Typesense 27.1 |
| --- | ---: | ---: | ---: | ---: |
| Indexing throughput | `14,553 docs/s` | `2,888 docs/s` | `1,663 docs/s` | `11,039 docs/s` |
| Broad contains search (p50) | `2.341 ms` | `121.349 ms` | `0.85 ms` *(1,000 hit cap)* | `17.624 ms` |
| Filtered + sorted + paginated (p50) | `7.097–9.562 ms` | `1,687–3,272 ms` | `0.88 ms` *(1,000 hit cap)* | `31.341 ms` |
| Fuzzy search (p50) | `22.161 ms` | — | `0.461 ms` | — |

At 5M–10M documents, FastSearch maintains sub-millisecond warm contains search (`0.305 ms` p50 at 5M) under bounded `256 MiB` container memory limits (`192.75 MiB` peak at 1M). See [docs/benchmarks-m18.md](docs/benchmarks-m18.md) and [docs/benchmarks-m19.md](docs/benchmarks-m19.md).

---

## Synchronization

Choose the synchronization strategy in `config/fastsearch.php` (`FASTSEARCH_SYNC_DRIVER`):

- **`manual`**: Index explicitly via `fastsearch:import`, `fastsearch:index`, `scout:import`, or model calls.
- **`queue`**: Dispatch Eloquent/Scout index updates to your Laravel queue.
- **`outbox`**: Transactional outbox table (`fastsearch_changes`) processed by `fastsearch:sync` so rolled-back SQL transactions never pollute the index (set `FASTSEARCH_SCOUT_DURABLE_SYNC=true` to route Scout mutations through the outbox). Run `php artisan migrate` when using `outbox`.
- **Bulk SQL triggers & reconciliation**: On MySQL 8.0/8.4, install optional triggers with `php artisan fastsearch:watch "App\Models\Product"` (`fastsearch:unwatch` to remove) to capture direct SQL `UPDATE`/`DELETE` queries, and run `php artisan fastsearch:reconcile --all --repair` to detect and repair any drift.

---

## Configuration

Key settings in `config/fastsearch.php`:

```php
'search' => [
    // 'native' (default), 'verified', or 'fallback'
    'policy' => env('FASTSEARCH_POLICY', 'native'),
    'fallback_on_unavailable' => env('FASTSEARCH_FALLBACK_ON_UNAVAILABLE'),
    'fallback_on_stale_index' => env('FASTSEARCH_FALLBACK_ON_STALE_INDEX'),
    'fallback_on_candidate_limit' => env('FASTSEARCH_FALLBACK_ON_CANDIDATE_LIMIT'),
],

'pagination' => [
    // Optional result window & counting strategy ('exact', 'bounded', or 'none')
    'max_total_hits' => env('FASTSEARCH_MAX_TOTAL_HITS', null),
    'count_mode' => env('FASTSEARCH_COUNT_MODE', 'exact'),
],
```

By default (`FASTSEARCH_POLICY=native`), SQL `LIKE` wildcard matching does **not** run silently when the native engine is unavailable or unindexed.

---

## Installation Diagnostics

Run `fastsearch:doctor` at any time to validate PHP, extensions, storage permissions, socket path length, binary architecture, daemon reachability, and protocol compatibility:

```bash
php artisan fastsearch:doctor

# Machine-readable output for CI/CD (exits non-zero on blocking failures)
php artisan fastsearch:doctor --json
```

---

## Production Deployment

In production, supervise `fastsearchd` with `systemd`, Supervisor, or a dedicated container process rather than relying on `exec()` from PHP-FPM.

### systemd service (`/etc/systemd/system/fastsearchd.service`)

```ini
[Unit]
Description=Laravel FastSearch Native Engine
After=network.target

[Service]
Type=simple
User=www-data
Group=www-data
ExecStart=/var/www/app/storage/fastsearch/engine/fastsearchd \
  --socket=/run/fastsearch/engine.sock \
  --index-dir=/var/www/app/storage/fastsearch/indexes
Restart=always
RestartSec=2
RuntimeDirectory=fastsearch
RuntimeDirectoryMode=0755

[Install]
WantedBy=multi-user.target
```

Set `FASTSEARCH_SOCKET=/run/fastsearch/engine.sock` in `.env` (keeps the Unix socket path well under Linux's 107-byte limit).

### Supervisor (`/etc/supervisor/conf.d/fastsearchd.conf`)

```ini
[program:fastsearchd]
command=/var/www/app/storage/fastsearch/engine/fastsearchd --socket=/run/fastsearch/engine.sock --index-dir=/var/www/app/storage/fastsearch/indexes
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/www/app/storage/fastsearch/logs/engine.log
stderr_logfile=/var/www/app/storage/fastsearch/logs/engine.err.log
```

### Docker

Run `fastsearchd` in your app image or sidecar sharing a socket volume (`/run/fastsearch/engine.sock`) and index volume (`storage/fastsearch/indexes`). Ensure the `www-data` (or app) user owns both volumes and `FASTSEARCH_SOCKET` is `<= 107` bytes.

---

## Troubleshooting

- **Socket path too long**: Linux limits Unix socket paths (`sun_path`) to 107 bytes. If your project path is long, set `FASTSEARCH_SOCKET=/run/fastsearch/engine.sock` or `/tmp/fastsearch.sock` in `.env`.
- **`mbstring` missing**: Run `composer check-platform-reqs` and install `php8.x-mbstring` for your OS/PHP version.
- **Daemon fails to start**: Inspect `storage/fastsearch/logs/engine.log` and run `php artisan fastsearch:doctor`.
- **Protocol mismatch after upgrade**: Run `php artisan fastsearch:install --force` and restart `fastsearchd`.

---

## Documentation

- [Installation Guide](docs/installation.md)
- [Deployment Topology](docs/deployment-topology.md)
- [Pagination and Bounded Counting](docs/pagination-and-counting.md)
- [Migrating from Scout (Meilisearch / Algolia / Typesense)](docs/migration-from-scout.md)
- [Compatibility Matrix](docs/compatibility.md)
- [Architecture](docs/architecture.md)
- [Engine Protocol](docs/engine-protocol.md)
- [Index Format](docs/index-format.md)
- [Synchronization](docs/synchronization.md)
- [Security](docs/security.md)
- [Benchmarks (M18 / M19)](docs/benchmarks-m19.md)
- [Upgrade Guide](docs/upgrade-guide.md)

---

## Contributing

Contributions are welcome via forks and pull requests! Please read [CONTRIBUTING.md](CONTRIBUTING.md), our [Code of Conduct](CODE_OF_CONDUCT.md), and [AGENTS.md](AGENTS.md) before opening a PR.

- **Local checks**: Run `composer validate --strict`, `composer lint`, `composer analyse`, `composer test`, and `cd engine && blood check && blood lint && blood test --engine native --all-reaching`.
- **Pull requests**: Target `main` using the PR template; all `CI Gate` checks must pass before merge.

---

## Security

Do **not** open public issues for security vulnerabilities. Report vulnerabilities privately via [GitHub Security Advisories](https://github.com/devravik/laravel-fastsearch/security/advisories/new) as described in [SECURITY.md](SECURITY.md).

---

## License

Laravel FastSearch is open-source software licensed under the [Apache-2.0 License](LICENSE).
