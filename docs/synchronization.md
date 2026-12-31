# Index Synchronization

FastSearch indexes are **eventually consistent** (`ADR-005`). SQL verification removes stale hits, and freshness lag checks fall back to SQL when pending outbox changes exceed `max_index_lag_seconds`.

## Supported Drivers (`config/fastsearch.php`)

- **`manual`** (default): Run `php artisan fastsearch:index <Model|--all>` or `php artisan fastsearch:reindex <Model>`.
- **`outbox`**: Model lifecycle events record `upsert`/`delete` rows inside the active SQL transaction in `fastsearch_changes`. Rolled-back transactions leave zero phantom rows.

## Laravel 13.x Observer Safety

`FastSearchable::bootFastSearchable()` registers `static::created()`, `static::updated()`, `static::deleted()`, `static::restored()`, and `static::forceDeleted()` closures directly rather than `static::observe()`, avoiding Laravel 13.x recursive `bootIfNotBooted()` errors during model boot.

## Processing Pending Changes

```sh
php artisan fastsearch:sync --limit=500
```

`SyncWorker` processes pending rows idempotently by re-reading authoritative SQL records (respecting soft deletes), batching upserts/deletes into `fastsearchd`, committing atomically, and acknowledging rows on success. Transient engine errors increment `attempts` and retain a truncated non-sensitive `last_error` up to `fastsearch.sync.max_attempts`.

## Bulk / Direct SQL Writes

Eloquent model events do not fire for bulk `UPDATE`/`DELETE` or raw SQL writes. After bulk operations, rebuild via:

```sh
php artisan fastsearch:reindex 'App\Models\Product'
```
