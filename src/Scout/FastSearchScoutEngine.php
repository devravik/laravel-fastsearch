<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use DevRavik\FastSearch\Contracts\EngineInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\Engine;

/**
 * First-class Laravel Scout engine backed by FastSearch's native Blood engine (FS-060).
 */
final class FastSearchScoutEngine extends Engine
{
    public function __construct(
        private readonly EngineInterface $engine,
        private readonly ScoutIndexSettings $settings,
        private readonly ScoutModelMapper $mapper,
        private readonly ScoutQueryMapper $queryMapper,
    ) {}

    /**
     * @param  EloquentCollection<int, Model>  $models
     */
    public function update($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        /** @var Model $first */
        $first = $models->first();
        $indexName = $this->settings->indexNameFor($first);
        $schema = $this->settings->schemaFor($first, $indexName);

        $documents = [];
        foreach ($models as $model) {
            $doc = $this->mapper->map($model, $indexName);
            if ($doc['id'] !== '') {
                $documents[] = $doc;
            }
        }

        if ($documents === []) {
            return;
        }

        $filterSchema = $this->mapper->inferBatchFilterSchema($first, $indexName, $documents);
        $this->engine->indexBatch($indexName, $documents, $filterSchema, $schema['sort_schema']);
        $this->engine->commit($indexName);
    }

    /**
     * @param  EloquentCollection<int, Model>  $models
     */
    public function delete($models): void
    {
        if ($models->isEmpty()) {
            return;
        }

        /** @var Model $first */
        $first = $models->first();
        $indexName = $this->settings->indexNameFor($first);

        $ids = [];
        foreach ($models as $model) {
            $key = method_exists($model, 'getScoutKey')
                ? $model->getScoutKey()
                : $model->getKey();
            if (is_scalar($key) && (string) $key !== '') {
                $ids[] = (string) $key;
            }
        }

        if ($ids !== []) {
            $this->engine->deleteBatch($indexName, $ids);
            $this->engine->compact($indexName);
        }
    }

    /**
     * @param  Builder<Model>  $builder
     * @return array<string, mixed>
     */
    public function search(Builder $builder): array
    {
        $indexName = $builder->index ?? $this->settings->indexNameFor($builder->model);
        $params = $this->queryMapper->map($builder);

        return $this->engine->search(
            $indexName,
            $params['query'],
            $params['mode'],
            $params['fields'],
            $params['limit'],
            $params['filters'],
            false,
            $params['sort'],
            0,
            true,
            $params['sort'] === [],
        );
    }

    /**
     * @param  Builder<Model>  $builder
     * @param  int  $perPage
     * @param  int  $page
     * @return array<string, mixed>
     */
    public function paginate(Builder $builder, $perPage, $page): array
    {
        $indexName = $builder->index ?? $this->settings->indexNameFor($builder->model);
        $perPage = max(1, (int) $perPage);
        $page = max(1, (int) $page);
        $offset = ($page - 1) * $perPage;
        $params = $this->queryMapper->map($builder, $perPage);

        return $this->engine->search(
            $indexName,
            $params['query'],
            $params['mode'],
            $params['fields'],
            $perPage,
            $params['filters'],
            false,
            $params['sort'],
            $offset,
            true,
            $params['sort'] === [],
        );
    }

    /**
     * @param  mixed  $results
     * @return Collection<int, string>
     */
    public function mapIds($results): Collection
    {
        if (! is_array($results) || ! is_array($results['ids'] ?? null)) {
            return collect();
        }

        return collect(array_values(array_map('strval', $results['ids'])));
    }

    /**
     * @param  Builder<Model>  $builder
     * @param  mixed  $results
     * @param  Model  $model
     * @return EloquentCollection<int, Model>
     */
    public function map(Builder $builder, $results, $model): EloquentCollection
    {
        $ids = $this->mapIds($results)->all();
        if ($ids === []) {
            return $model->newCollection();
        }

        /** @var array<string, int> $positions */
        $positions = array_flip($ids);

        /** @var EloquentCollection<int, Model> $models */
        $models = method_exists($model, 'getScoutModelsByIds')
            ? $model->getScoutModelsByIds($builder, $ids)
            : $model->newQuery()->whereIn($model->getQualifiedKeyName(), $ids)->get();

        return $models->filter(static function (Model $m) use ($positions): bool {
            $key = method_exists($m, 'getScoutKey') ? (string) $m->getScoutKey() : (string) $m->getKey();

            return isset($positions[$key]);
        })->sortBy(static function (Model $m) use ($positions): int {
            $key = method_exists($m, 'getScoutKey') ? (string) $m->getScoutKey() : (string) $m->getKey();

            return $positions[$key] ?? PHP_INT_MAX;
        })->values();
    }

    /**
     * @param  Builder<Model>  $builder
     * @param  mixed  $results
     * @param  Model  $model
     * @return LazyCollection<int, Model>
     */
    public function lazyMap(Builder $builder, $results, $model): LazyCollection
    {
        return LazyCollection::make(function () use ($builder, $results, $model): \Generator {
            yield from $this->map($builder, $results, $model);
        });
    }

    /**
     * @param  mixed  $results
     */
    public function getTotalCount($results): int
    {
        if (! is_array($results)) {
            return 0;
        }

        if (is_int($results['total_candidates'] ?? null)) {
            return $results['total_candidates'];
        }

        return is_array($results['ids'] ?? null) ? count($results['ids']) : 0;
    }

    /**
     * @param  Model  $model
     */
    public function flush($model): void
    {
        $indexName = $this->settings->indexNameFor($model);
        $this->engine->dropIndex($indexName);
    }

    /**
     * @param  string  $name
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function createIndex($name, array $options = []): array
    {
        return ['created' => true, 'index' => $name];
    }

    /**
     * @param  string  $name
     * @return array<string, mixed>
     */
    public function deleteIndex($name): array
    {
        return $this->engine->dropIndex($name);
    }
}
