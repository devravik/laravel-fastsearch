<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Concerns;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\ModelObserver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;

/**
 * Enables FastSearch configuration, scopeFastSearch(), and optional outbox sync
 * on an Eloquent model.
 */
trait FastSearchable
{
    public static function bootFastSearchable(): void
    {
        if (config('fastsearch.sync.driver', 'manual') !== 'outbox') {
            return;
        }

        // Prevent duplicate change processing when Laravel Scout's Searchable trait
        // is also active on the model with SCOUT_DRIVER=fastsearch.
        if (
            config('scout.driver') === 'fastsearch'
            && in_array('Laravel\Scout\Searchable', class_uses_recursive(static::class), true)
        ) {
            return;
        }

        // Register closures directly rather than calling static::observe() to avoid
        // Laravel 13.x recursive bootIfNotBooted() when resolving observer dependencies.
        static::created(static function (Model $model): void {
            App::make(ModelObserver::class)->created($model);
        });
        static::updated(static function (Model $model): void {
            App::make(ModelObserver::class)->updated($model);
        });
        static::deleted(static function (Model $model): void {
            App::make(ModelObserver::class)->deleted($model);
        });
        if (method_exists(static::class, 'restored')) {
            static::restored(static function (Model $model): void {
                App::make(ModelObserver::class)->restored($model);
            });
        }
        if (method_exists(static::class, 'forceDeleted')) {
            static::forceDeleted(static function (Model $model): void {
                App::make(ModelObserver::class)->forceDeleted($model);
            });
        }
    }

    /**
     * Override on the model to configure searchable, filterable, and sortable columns.
     *
     * @return array{searchable: array<int, string>, filterable?: array<int, string>, sortable?: array<int, string>}
     */
    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => [],
            'filterable' => [],
            'sortable' => [],
        ];
    }

    public function fastSearchIndexName(): string
    {
        $table = strtolower($this->getTable());
        $normalized = preg_replace('/[^a-z0-9_-]+/', '_', $table);

        return trim(is_string($normalized) ? $normalized : $table, '_-');
    }

    /**
     * @param  Builder<static>  $query
     * @param  array<int, string>|null  $columns
     * @return Builder<static>
     */
    public function scopeFastSearch(
        Builder $query,
        string $term,
        ?array $columns = null,
        string $mode = 'contains'
    ): Builder {
        /** @var FastSearchManager $manager */
        $manager = App::make(FastSearchManager::class);

        return $manager->applyScope($query, $term, $columns, $mode);
    }
}
