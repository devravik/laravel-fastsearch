<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\SyncCoordinator;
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
    private bool $deferCommits = false;

    /** @var array<string, bool> */
    private array $pendingCommitIndexes = [];

    public function __construct(
        private readonly EngineInterface $engine,
        private readonly ScoutIndexSettings $settings,
        private readonly ScoutModelMapper $mapper,
        private readonly ScoutQueryMapper $queryMapper,
        private readonly ?SyncCoordinator $coordinator = null,
    ) {}

    /**
     * Defer per-chunk commits during bulk Scout imports so a single segment is committed at the end.
     */
    public function beginBulkImport(): void
    {
        $this->deferCommits = true;
    }

    /**
     * Flush pending deferred commits (or a specific index) and exit bulk-import mode.
     */
    public function endBulkImport(?string $indexName = null): void
    {
        $this->deferCommits = false;

        $targets = $indexName !== null
            ? (isset($this->pendingCommitIndexes[$indexName]) ? [$indexName] : [])
            : array_keys($this->pendingCommitIndexes);

        foreach ($targets as $target) {
            unset($this->pendingCommitIndexes[$target]);
            if ($this->engine instanceof SocketEngine) {
                $this->engine->commitAndConfirm($target);
            } else {
                $this->engine->commit($target);
            }
        }
    }

    /**
     * Execute a bulk Scout callback with deferred commits and commit once at completion.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutImmediateCommit(callable $callback): mixed
    {
        $wasDeferred = $this->deferCommits;
        $this->deferCommits = true;

        try {
            return $callback();
        } finally {
            if (! $wasDeferred) {
                $this->endBulkImport();
            }
        }
    }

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

        if ($this->coordinator !== null && $this->coordinator->shouldUseDurableOutboxForScout()) {
            $this->coordinator->enqueueScoutBatch($models, $indexName, ChangeRepository::OP_UPSERT);

            return;
        }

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
        $sortSchema = $schema['sort_schema'];

        $this->runAfterModelCommit($first, function () use ($indexName, $documents, $filterSchema, $sortSchema): void {
            $this->engine->indexBatch($indexName, $documents, $filterSchema, $sortSchema);
            if ($this->deferCommits) {
                $this->pendingCommitIndexes[$indexName] = true;

                return;
            }

            if ($this->engine instanceof SocketEngine) {
                $this->engine->commitAndConfirm($indexName);
            } else {
                $this->engine->commit($indexName);
            }
        });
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

        if ($this->coordinator !== null && $this->coordinator->shouldUseDurableOutboxForScout()) {
            $this->coordinator->enqueueScoutBatch($models, $indexName, ChangeRepository::OP_DELETE);

            return;
        }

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
            $this->runAfterModelCommit($first, function () use ($indexName, $ids): void {
                $this->engine->deleteBatch($indexName, $ids);
            });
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
        $filters = $this->enforceTenantFilter($builder->model, $indexName, $params['filters']);
        $pagination = $this->resolvePagination($builder, $indexName);

        if ($params['mode'] === 'fuzzy') {
            if ($filters !== []) {
                throw new FastSearchException('Scout fuzzy search does not currently support pre-filtered tenant or where constraints.');
            }
            $distance = $this->resolveFuzzyDistance($builder);

            return $this->engine->fuzzy($indexName, $params['query'], $params['fields'], $distance, $params['limit']);
        }

        return $this->engine->search(
            $indexName,
            $params['query'],
            $params['mode'],
            $params['fields'],
            $params['limit'],
            $filters,
            false,
            $params['sort'],
            0,
            true,
            $params['sort'] === [],
            [],
            $pagination['count_mode'],
            $pagination['count_limit'],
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
        $filters = $this->enforceTenantFilter($builder->model, $indexName, $params['filters']);
        $pagination = $this->resolvePagination($builder, $indexName);
        $maxHits = $pagination['max_total_hits'];

        if ($maxHits !== null && $offset >= $maxHits) {
            return [
                'ids' => [],
                'total_candidates' => $maxHits,
                'count_mode' => $pagination['count_mode'],
                'total_is_exact' => false,
                'has_more' => false,
                'truncated' => false,
            ];
        }

        $effectiveLimit = $maxHits !== null ? min($perPage, $maxHits - $offset) : $perPage;

        if ($params['mode'] === 'fuzzy') {
            if ($filters !== []) {
                throw new FastSearchException('Scout fuzzy search does not currently support pre-filtered tenant or where constraints.');
            }
            $distance = $this->resolveFuzzyDistance($builder);
            $fuzzyRes = $this->engine->fuzzy($indexName, $params['query'], $params['fields'], $distance, min(50000, $offset + $effectiveLimit));
            $ids = array_slice($fuzzyRes['ids'], $offset, $effectiveLimit);
            $scores = array_slice($fuzzyRes['scores'], $offset, $effectiveLimit);
            $hasMore = $fuzzyRes['total_candidates'] > ($offset + count($ids));
            if ($maxHits !== null && $offset + count($ids) >= $maxHits) {
                $hasMore = false;
            }

            return [
                'ids' => $ids,
                'scores' => $scores,
                'total_candidates' => $fuzzyRes['total_candidates'],
                'count_mode' => $pagination['count_mode'],
                'total_is_exact' => true,
                'has_more' => $hasMore,
                'truncated' => $fuzzyRes['truncated'],
            ];
        }

        $res = $this->engine->search(
            $indexName,
            $params['query'],
            $params['mode'],
            $params['fields'],
            $effectiveLimit,
            $filters,
            false,
            $params['sort'],
            $offset,
            true,
            $params['sort'] === [],
            [],
            $pagination['count_mode'],
            $pagination['count_limit'],
        );

        if ($maxHits !== null && $offset + count($res['ids']) >= $maxHits) {
            $res['has_more'] = false;
        }

        return $res;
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

        $typedIds = $model->getKeyType() === 'int'
            ? array_map(static fn (string $id): int|string => ctype_digit($id) ? (int) $id : $id, $ids)
            : $ids;

        if (method_exists($model, 'getScoutModelsByIds')) {
            /** @var EloquentCollection<int, Model> $models */
            $models = $model->getScoutModelsByIds($builder, $typedIds);
        } elseif (count($typedIds) === 1) {
            /** @var EloquentCollection<int, Model> $models */
            $models = $model->newQuery()->where($model->getQualifiedKeyName(), '=', $typedIds[0])->get();

            return $models;
        } else {
            /** @var EloquentCollection<int, Model> $models */
            $models = $model->newQuery()->whereIn($model->getQualifiedKeyName(), $typedIds)->get();
        }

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

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function enforceTenantFilter(Model $model, string $indexName, array $filters): array
    {
        $tenantCfg = $this->settings->tenantConfigFor($model, $indexName);
        if (! $tenantCfg['require_tenant']) {
            return $filters;
        }

        $tenantId = TenantContext::resolve($model);
        if ($tenantId === null) {
            throw new FastSearchException(sprintf(
                'Tenant context is required for Scout searches on index "%s" (column "%s").',
                $indexName,
                $tenantCfg['tenant_column'],
            ));
        }

        $tenantClause = [
            'field' => $tenantCfg['tenant_column'],
            'op' => 'eq',
            'value' => $tenantId,
        ];

        if ($filters === []) {
            return $tenantClause;
        }

        return [
            'op' => 'and',
            'clauses' => [$tenantClause, $filters],
        ];
    }

    private function runAfterModelCommit(Model $model, callable $callback): void
    {
        $connection = $model->getConnection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($callback);

            return;
        }

        $callback();
    }

    /**
     * @param  Builder<Model>  $builder
     * @return array{max_total_hits: ?int, count_mode: string, count_limit: int}
     */
    private function resolvePagination(Builder $builder, string $indexName): array
    {
        $cfg = $this->settings->paginationFor($indexName);
        $rawMax = $builder->options['max_total_hits'] ?? $cfg['max_total_hits'];
        $maxTotalHits = is_int($rawMax) || (is_string($rawMax) && is_numeric($rawMax))
            ? max(1, (int) $rawMax)
            : null;

        $rawMode = $builder->options['count_mode'] ?? $cfg['count_mode'];
        $countMode = in_array($rawMode, ['exact', 'bounded', 'none'], true) ? $rawMode : 'exact';
        $countLimit = $countMode === 'bounded' ? ($maxTotalHits ?? 1000) : 0;

        return [
            'max_total_hits' => $maxTotalHits,
            'count_mode' => $countMode,
            'count_limit' => $countLimit,
        ];
    }

    /**
     * @param  Builder<Model>  $builder
     */
    private function resolveFuzzyDistance(Builder $builder): int
    {
        $raw = $builder->options['fuzzy_distance'] ?? $builder->options['max_distance'] ?? 1;

        return is_numeric($raw) ? max(0, min(2, (int) $raw)) : 1;
    }
}
