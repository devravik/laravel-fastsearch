<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use DevRavik\FastSearch\Contracts\EngineInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class IndexBuilder
{
    private EngineInterface $engine;

    private ModelRegistry $registry;

    private DocumentMapper $mapper;

    private int $batchSize;

    public function __construct(
        EngineInterface $engine,
        ModelRegistry $registry,
        DocumentMapper $mapper,
        int $batchSize = 1000
    ) {
        $this->engine = $engine;
        $this->registry = $registry;
        $this->mapper = $mapper;
        $this->batchSize = max(1, $batchSize);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  (callable(int): void)|null  $onBatch
     */
    public function build(string $modelClass, ?callable $onBatch = null): int
    {
        $indexName = $this->registry->indexNameFor($modelClass);
        $model = new $modelClass;
        $columns = $this->mapper->selectableColumns($model);
        $indexed = 0;

        $model->newQuery()
            ->select($columns)
            ->chunkById($this->batchSize, function (Collection $records) use ($indexName, &$indexed, $onBatch): void {
                $documents = [];
                /** @var Model $record */
                foreach ($records as $record) {
                    $doc = $this->mapper->map($record);
                    if ($doc['id'] !== '') {
                        $documents[] = $doc;
                    }
                }

                if ($documents !== []) {
                    $this->engine->indexBatch($indexName, $documents);
                    $indexed += count($documents);
                    if ($onBatch !== null) {
                        $onBatch($indexed);
                    }
                }
            });

        $this->engine->commit($indexName);

        return $indexed;
    }
}
