# Migrating from Laravel Scout (Meilisearch, Algolia, Typesense) to FastSearch

Laravel FastSearch includes a first-class Laravel Scout driver (`fastsearch`) backed by the native Blood search engine. Existing applications using Meilisearch, Algolia, or Typesense can switch to FastSearch without rewriting their `Searchable` models or search queries.

---

## 5-Minute Migration Guide

### 1. Install FastSearch

```bash
composer require devravik/laravel-fastsearch
php artisan fastsearch:install
```

Ensure `fastsearchd` is running or managed by your supervisor / systemd configuration.

### 2. Switch the Scout Driver

Update `.env`:

```dotenv
SCOUT_DRIVER=fastsearch
```

### 3. Configure Index Settings

In `config/scout.php`, declare filterable, sortable, and stored attributes per index under `fastsearch.index-settings`:

```php
'fastsearch' => [
    'index-settings' => [
        'products' => [
            'filterableAttributes' => [
                'category_id' => 'integer',
                'status' => 'string',
                'price' => 'integer',
                'is_active' => 'boolean',
                'created_at' => 'datetime',
            ],
            'sortableAttributes' => [
                'price' => 'integer',
                'created_at' => 'datetime',
            ],
            'storedAttributes' => [
                'id',
                'name',
                'price',
                'category_id',
                'status',
            ],
        ],
    ],
],
```

### 4. Import Existing Models

```bash
php artisan scout:import "App\Models\Product"
```

### 5. Run Your Existing Scout Queries

Your existing `Laravel\Scout\Searchable` models and queries continue to work:

```php
Product::search('wireless')
    ->where('category_id', 10)
    ->where('status', 'active')
    ->orderBy('price', 'asc')
    ->paginate(20);
```

---

## Choosing Between Mode A, Mode B, and Mode C

All three modes execute text search, filtering, ranking, sorting, and pagination on the same native Blood engine:

| Mode | API Entry Point | Database Queries | Best For |
| --- | --- | --- | --- |
| **Mode A — Eloquent Search** | `Product::fastSearch(...)` | Hydration + SQL scopes/relationships | Deep Eloquent workflows, complex SQL joins/scopes |
| **Mode B — Laravel Scout** | `Product::search(...)` | Eloquent model hydration (`whereKey`) | Zero-friction migration from Meilisearch / Algolia / Typesense |
| **Mode C — Direct Index Search** | `FastSearch::index('products')->search(...)` | **Zero SQL queries** | High-throughput APIs, autocomplete, product catalogues, faceted search |

### Mode C Example (Direct Index Search with Facets)

Native facet aggregation is supported in **Mode C (`DirectSearchBuilder`)** and `SocketEngine::search()` (Scout `Builder` facet integration and filtered fuzzy search are planned for `v0.4.0`):

```php
use DevRavik\FastSearch\Facades\FastSearch;

$results = FastSearch::index('products')
    ->forTenant(auth()->user()->tenant_id)
    ->search('wireless')
    ->where('category_id', 10)
    ->whereBetween('price', [100, 2000])
    ->orderBy('price', 'asc')
    ->facets(['category_id', 'status'])
    ->paginate(20);

$hits = $results->hits();
$facets = $results->facets(); // ['category_id' => [...], 'status' => [...]]
```

---

## Feature & Configuration Mapping

| Meilisearch / Algolia / Typesense | FastSearch Equivalent |
| --- | --- |
| `SCOUT_DRIVER=meilisearch` / `algolia` / `typesense` | `SCOUT_DRIVER=fastsearch` |
| `filterableAttributes` | `scout.fastsearch.index-settings.<index>.filterableAttributes` |
| `sortableAttributes` | `scout.fastsearch.index-settings.<index>.sortableAttributes` |
| `displayedAttributes` | `scout.fastsearch.index-settings.<index>.storedAttributes` |
| `->where('field', $val)` | Supported natively via Blood bitmap/range filter indexes |
| `->whereIn('field', $vals)` | Supported natively |
| `->orderBy('field', 'asc'\|'desc')` | Supported natively via Blood sort columns |
| `->paginate($perPage)` | Supported natively with exact candidate counts |
| `php artisan scout:import` / `scout:flush` | Supported via `FastSearchScoutEngine::update()` and `flush()` |

---

## Important Differences & Known Limitations

1. **Typed Filter & Sort Schemas**: Unlike schema-less JSON engines, FastSearch stores typed filter and sort columns (`integer`, `string`, `boolean`, `float`, `datetime`) for compact bitmap and range evaluation. Declare schemas explicitly in `scout.fastsearch.index-settings` or `fastSearchConfiguration()`.
2. **Engine-Specific Callbacks**: Custom third-party callbacks passed to `Model::search($query, function ($meilisearch, ...) { ... })` that invoke Meilisearch/Algolia/Typesense SDK methods must be migrated to FastSearch builder methods (`->where()`, `->orderBy()`) or `DirectSearchBuilder`.
3. **Observer Deduplication**: Do **not** attach both `Laravel\Scout\Searchable` and `DevRavik\FastSearch\Concerns\FastSearchable` to the same Eloquent model, or model lifecycle events will index the record twice.
4. **Authorization & Tenant Isolation**: In Mode C (`DirectSearchBuilder`), configure `fastsearch.direct_search.require_tenant` or register an authorizer via `->authorize(...)` / `->forTenant(...)` so tenant boundaries are enforced before pagination and facet aggregation.
5. **Eventual Consistency**: Native index updates are asynchronous relative to database transactions unless synchronized explicitly; Eloquent/Scout hydration (`Mode A` and `Mode B`) reads authoritative model attributes from SQL.
