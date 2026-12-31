<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use DevRavik\FastSearch\Contracts\EngineInterface;

final class IndexManager
{
    private EngineInterface $engine;

    private ModelRegistry $registry;

    private IndexBuilder $builder;

    public function __construct(
        EngineInterface $engine,
        ModelRegistry $registry,
        IndexBuilder $builder
    ) {
        $this->engine = $engine;
        $this->registry = $registry;
        $this->builder = $builder;
    }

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
        $indexName = $this->registry->indexNameFor($modelOrIndex);

        return $this->engine->dropIndex($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function compact(string $modelOrIndex): array
    {
        $indexName = $this->registry->indexNameFor($modelOrIndex);

        return $this->engine->compact($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(string $modelOrIndex): array
    {
        $indexName = $this->registry->indexNameFor($modelOrIndex);

        return $this->engine->verify($indexName);
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(?string $modelOrIndex = null): array
    {
        $indexName = $modelOrIndex !== null ? $this->registry->indexNameFor($modelOrIndex) : null;

        return $this->engine->stats($indexName);
    }
}
