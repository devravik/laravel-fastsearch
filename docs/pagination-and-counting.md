# Configurable Pagination and Bounded Search

FastSearch supports both **exact** counting (default for backward compatibility) and **bounded / page-only** execution inspired by Meilisearch's `maxTotalHits` strategy.

## Configuration

### Global (`config/fastsearch.php`)

```php
'pagination' => [
    'max_total_hits' => env('FASTSEARCH_MAX_TOTAL_HITS', null),
    'count_mode' => env('FASTSEARCH_COUNT_MODE', 'exact'),
],
```

For public-facing search APIs prioritizing sub-millisecond latency:

```dotenv
FASTSEARCH_MAX_TOTAL_HITS=1000
FASTSEARCH_COUNT_MODE=bounded
```

### Laravel Scout (`config/scout.php`)

```php
'fastsearch' => [
    'index-settings' => [
        'products' => [
            'pagination' => [
                'maxTotalHits' => 1000,
                'countMode' => 'bounded',
            ],
        ],
        'customers' => [
            'pagination' => [
                'maxTotalHits' => null,
                'countMode' => 'exact',
            ],
        ],
    ],
],
```

## Direct Search API

```php
$result = FastSearch::index('products')
    ->search('iphone')
    ->maxTotalHits(1000)
    ->countBounded(1000)
    ->paginate(20);
```

- `countExact()`: Computes the complete eligible hit count (`totalRelation() === 'eq'`, `totalIsExact() === true`).
- `countBounded(int $limit = 1000)`: Stops counting and substring verification once `$limit + 1` eligible hits are known (`totalRelation() === 'gte'` when capped).
- `simplePaginate(int $perPage = 20, int $page = 1)`: Page-only execution (`count_mode = 'none'`) that finds only the requested page plus one lookahead hit for `hasMore()`.
- `maxTotalHits(?int $limit)`: Limits the accessible pagination window (`offset < $limit`); pages beyond the window return empty hits with `hasMore() === false`.
- `SearchResult::toArray()` exposes `total`, `total_relation` (`'eq'` or `'gte'`), `total_is_exact`, `count_mode`, `max_total_hits`, `page`, `per_page`, `has_more`, and `facets`.

> Note: When `facets([...])` are requested, FastSearch still computes complete facet counts over all matching candidates while keeping hit counting governed by `countMode()`.

## Performance Tips

1. **Use `bounded` or `simplePaginate` for customer-facing search**: `countExact()` must count every matching record, whereas `countBounded(1000)` and `simplePaginate(20)` can early-terminate once enough candidates are verified (sub-millisecond at 100K–1M+ records).
2. **Use relevance ranking when attribute sorting is not required**: Omitting `orderBy(...)` lets FastSearch return top-ranked hits without sorting the entire candidate set.
3. **Leave `fields` empty when searching all searchable fields**: Passing `null` or `[]` (the default) avoids per-field filtering overhead; passing all configured searchable fields explicitly is also automatically detected and fast-pathed.
4. **Compact after large incremental updates**: Bulk-import with `php artisan fastsearch:import "App\Models\Product" --chunk=2000 --fresh` (single commit), and run `php artisan fastsearch:compact products` after heavy update bursts to keep queries on a single segment.
