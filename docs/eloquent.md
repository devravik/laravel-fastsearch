# Eloquent Integration

The SQL database remains the **single authoritative record store** (`ADR-004`). FastSearch narrows candidate primary keys over a local Unix domain socket and verifies every result inside grouped SQL `WHERE` clauses.

## Model Setup

```php
use DevRavik\FastSearch\Concerns\FastSearchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Product extends Model
{
    use FastSearchable;
    use SoftDeletes;

    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => ['name', 'description', 'sku'],
            'filterable' => ['tenant_id', 'status', 'category_id'],
            'sortable' => ['price', 'created_at'],
        ];
    }
}
```

Only columns listed in `searchable` are mapped by `DocumentMapper` and indexed by `fastsearchd`. Requesting an unconfigured column in `fastSearch($term, ['secret_token'])` throws `FastSearchException`.

## Querying

```php
// Default literal substring search (SQL wildcards %, _, ! are escaped with ESCAPE '!')
Product::query()
    ->where('tenant_id', $tenantId)
    ->where('status', 'active')
    ->fastSearch('iphone')
    ->orderBy('price')
    ->paginate(20);

// Restrict search to specific configured columns and modes ('contains', 'prefix', 'exact', 'tokens')
Product::query()->fastSearch('SAM-S25', ['sku'], 'exact')->get();
Product::query()->fastSearch('sam gal', ['name'], 'prefix')->get();
Product::query()->fastSearch('pro apple', ['name'], 'tokens')->get();
```

## Automatic SQL Fallback

`QueryPlanner` and `CandidateResolver` fall back safely to equivalent grouped SQL when:

- `fastsearch.enabled` is `false`
- the query is empty or exceeds `max_query_length`
- the requested mode is unsupported
- the engine is unavailable, times out, or returns an error
- the candidate set exceeds `max_candidate_ids` (never silently truncated)
- an active SQL transaction is open (`fallback.on_active_transaction`)
- pending `outbox` lag exceeds `max_index_lag_seconds` (`fallback.on_stale_index`)

## Autocomplete & Typo Tolerance

`EngineInterface` and `SocketEngine` also expose:

- `$engine->suggest('products', 'ip', 10)` — prefix autocomplete ordered by active doc count then term
- `$engine->fuzzy('products', 'iphoen', ['name'], 1, 50)` — Damerau-Levenshtein search (max distance capped at `2`)
