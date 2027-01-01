<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use DevRavik\FastSearch\Indexing\ModelRegistry;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared durable synchronization coordinator for Eloquent and Scout (FS-172, FS-173).
 */
final readonly class SyncCoordinator
{
    public function __construct(
        private ChangeRepository $changes,
        private ModelRegistry $registry,
    ) {}

    public function shouldUseDurableOutboxForScout(): bool
    {
        return (bool) config('fastsearch.sync.scout_durable_sync', false);
    }

    /**
     * @param  EloquentCollection<int, Model>  $models
     */
    public function enqueueScoutBatch(EloquentCollection $models, string $indexName, string $operation): int
    {
        $seen = [];
        $count = 0;

        foreach ($models as $model) {
            $key = method_exists($model, 'getScoutKey')
                ? $model->getScoutKey()
                : $model->getKey();

            if (! is_scalar($key) || (string) $key === '') {
                continue;
            }

            $recordId = (string) $key;
            if (isset($seen[$recordId])) {
                continue;
            }
            $seen[$recordId] = true;
            $this->changes->record($indexName, $recordId, $operation);
            $count++;
        }

        return $count;
    }

    public function recordModelMutation(Model $model, string $operation): void
    {
        $key = $model->getKey();
        if (! is_scalar($key) || (string) $key === '') {
            return;
        }

        $indexName = $this->registry->indexNameFor(get_class($model));
        $this->changes->record($indexName, (string) $key, $operation);
    }
}
