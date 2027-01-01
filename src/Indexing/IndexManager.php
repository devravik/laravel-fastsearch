<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use Illuminate\Database\Eloquent\Model;

final readonly class IndexManager
{
    public function __construct(
        private EngineInterface $engine,
        private ModelRegistry $registry,
        private IndexBuilder $builder,
        private ?ScoutIndexSettings $scoutSettings = null,
    ) {}

    public function build(string $modelOrIndex, ?callable $onBatch = null): int
    {
        $modelClass = $this->registry->modelClassFor($modelOrIndex);

        return $this->builder->build($modelClass, $onBatch);
    }

    public function reindex(string $modelOrIndex, ?callable $onBatch = null): int
    {
        $indexName = $this->registry->indexNameFor($modelOrIndex);
        $modelClass = $this->registry->modelClassFor($indexName);

        $this->engine->dropIndex($indexName);

        return $this->builder->build($modelClass, $onBatch);
    }

    /**
     * @return array<string, mixed>
     */
    public function drop(string $modelOrIndex): array
    {
        $indexName = $this->resolveIndexName($modelOrIndex);

        return $this->engine->dropIndex($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function compact(string $modelOrIndex): array
    {
        $indexName = $this->resolveIndexName($modelOrIndex);

        return $this->engine->compact($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(string $modelOrIndex): array
    {
        $indexName = $this->resolveIndexName($modelOrIndex);

        return $this->engine->verify($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(?string $modelOrIndex = null): array
    {
        $indexName = $modelOrIndex !== null ? $this->resolveIndexName($modelOrIndex) : null;

        return $this->engine->stats($indexName);
    }

    /**
     * Resolve a FastSearchable model, Laravel Scout Searchable model, or raw index name.
     */
    private function resolveIndexName(string $modelOrIndex): string
    {
        try {
            return $this->registry->indexNameFor($modelOrIndex);
        } catch (FastSearchException) {
            // Fall through to Scout model or raw index name resolution.
        }

        if (class_exists($modelOrIndex) && is_subclass_of($modelOrIndex, Model::class)) {
            /** @var Model $instance */
            $instance = new $modelOrIndex;
            if ($this->scoutSettings !== null && method_exists($instance, 'searchableAs')) {
                $indexName = $this->scoutSettings->indexNameFor($instance);
                ProtocolFrame::validateIndexName($indexName);

                return $indexName;
            }
            if (method_exists($instance, 'searchableAs')) {
                $raw = $instance->searchableAs();
                if (is_string($raw) && $raw !== '') {
                    ProtocolFrame::validateIndexName($raw);

                    return $raw;
                }
            }

            throw new FastSearchException('Unknown FastSearch model or index: '.$modelOrIndex);
        }

        ProtocolFrame::validateIndexName($modelOrIndex);

        return $modelOrIndex;
    }
}
