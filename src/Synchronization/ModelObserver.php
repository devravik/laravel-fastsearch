<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use DevRavik\FastSearch\Indexing\ModelRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Records model mutations into the durable fastsearch_changes outbox table.
 * Because inserts execute on the model's current DB transaction, rolled-back
 * transactions never leave phantom change rows (ADR-005).
 */
final class ModelObserver
{
    private ChangeRepository $changes;

    private ModelRegistry $registry;

    public function __construct(ChangeRepository $changes, ModelRegistry $registry)
    {
        $this->changes = $changes;
        $this->registry = $registry;
    }

    public function created(Model $model): void
    {
        $this->recordModel($model, ChangeRepository::OP_UPSERT);
    }

    public function updated(Model $model): void
    {
        $this->recordModel($model, ChangeRepository::OP_UPSERT);
    }

    public function restored(Model $model): void
    {
        $this->recordModel($model, ChangeRepository::OP_UPSERT);
    }

    public function deleted(Model $model): void
    {
        $this->recordModel($model, ChangeRepository::OP_DELETE);
    }

    public function forceDeleted(Model $model): void
    {
        $this->recordModel($model, ChangeRepository::OP_DELETE);
    }

    private function recordModel(Model $model, string $operation): void
    {
        $key = $model->getKey();
        if (! is_scalar($key) || (string) $key === '') {
            return;
        }

        $indexName = $this->registry->indexNameFor(get_class($model));
        $this->changes->record($indexName, (string) $key, $operation);
    }
}
