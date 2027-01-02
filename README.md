# Laravel FastSearch

> **Release Candidate (`v0.3.0-rc.1`)** — Feature-frozen for 7-day production soak & community validation before `v0.3.0`. Install with `^0.3@RC` (see Quick Start below).

**High-performance native search for Laravel.**

FastSearch is a lightweight, self-hosted search engine powered by Blood. It integrates with Laravel Scout and Eloquent, providing fast full-text search, typo tolerance, filtering, sorting, pagination, and Direct Index facets without requiring a separate search server.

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
- **Native filtering, ranking, sorting, pagination, and Direct facets**: Execute filtered, sorted queries directly in the engine (`DirectSearchBuilder::facets()`; Scout-native facet builder integration is planned for `v0.4.0`).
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

Because `v0.3.0-rc.1` is currently a release candidate, specify the `@RC` stability constraint (or pin `0.3.0-rc.1`) in standard Laravel projects:

```bash
composer require laravel/scout devravik/laravel-fastsearch:^0.3@RC
# Or pin the exact release candidate:
# composer require laravel/scout devravik/laravel-fastsearch:0.3.0-rc.1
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

1. Install FastSearch and the native engine (`composer require devravik/laravel-fastsearch:^0.3@RC` and `php artisan fastsearch:install`).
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

### Current Search Limitations (`v0.3.0-rc.1`)

- **Fuzzy search (`search(..., 'fuzzy')` / `fuzzy()`)**: Runs as an unfiltered, relevance-ranked search capped at 50,000 candidates. Combining fuzzy mode with `where()`, `forTenant()`, `orderBy()`, or `facets()` throws `FastSearchException` rather than silently ignoring constraints; filtered fuzzy search is planned for `v0.4.0`.
- **Facets**: Native facet aggregation is available in `DirectSearchBuilder::facets(['category_id', 'status'])` and `SocketEngine::search()`; Scout-native facet builder integration is planned for `v0.4.0`.

---

## Performance Benchmarks

### Latest Application Benchmark (`v0.3.0-beta.26`, 300,000 Products)

Measured in the Laravel benchmark suite comparing FastSearch (`fastsearchd`), `meilisearch`, and `typesense` on 300,000 products (reproducible benchmark scripts under [`benchmarks/`](benchmarks/)):

| Metric (300K products) | FastSearch Direct | FastSearch Scout | Meilisearch | Typesense |
| --- | ---: | ---: | ---: | ---: |
| Search p50 | **`2.269 ms`** | `3.909 ms` | `2.873 ms` | `15.315 ms` |
| Search p95 | **`3.010 ms`** | `4.961 ms` | `3.987 ms` | `16.384 ms` |
| Maximum QPS | `603.74` | `489.26` | **`604.08`** | `213.84` |
| CRUD synchronization | **`10.290 ms`** | — | `159.635 ms` | `10.521 ms` |
| Serving memory (PSS) | **`170.02 MiB`** | — | `792.18 MiB`* | `534.07 MiB`* |
| Index storage | **`180.26 MiB`** | `180.26 MiB` | `595.28 MiB` | — |

\*Meilisearch (`792.18 MiB`) and Typesense (`534.07 MiB`) serving PSS values are from Suite #20 on the identical 300K dataset (`Beta.25` FastSearch Direct PSS: `169.91 MiB`).

### Historical Scale Benchmarks (1M–10M Documents)

At 1M–10M documents (`FSS1` v1 baseline; full methodology, hardware details, and both favorable and unfavorable results in [docs/benchmarks-m18.md](docs/benchmarks-m18.md) and [docs/benchmarks-m19.md](docs/benchmarks-m19.md)), FastSearch achieves `14,553 docs/s` bulk indexing, `2.341 ms` p50 broad contains search at 1M, and `0.305 ms` warm contains search at 5M under `256 MiB` container memory limits (`192.75 MiB` peak at 1M).

---

## Synchronization

Choose the synchronization strategy in `config/fastsearch.php` (`FASTSEARCH_SYNC_DRIVER`):

- **`manual`** *(default for quick-start development)*: Index explicitly via `fastsearch:import`, `fastsearch:index`, `scout:import`, or model calls.
- **`queue`**: Dispatch Eloquent/Scout index updates to your Laravel queue.
- **`outbox`** *(recommended for production)*: Transactional outbox table (`fastsearch_changes`) processed by `fastsearch:sync` so rolled-back SQL transactions never pollute the index and transient daemon outages recover automatically:
  ```dotenv
  FASTSEARCH_SYNC_DRIVER=outbox
  FASTSEARCH_SCOUT_DURABLE_SYNC=true
  ```
  Run `php artisan migrate` and supervise `php artisan fastsearch:sync` alongside your queue workers.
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
