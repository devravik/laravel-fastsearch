<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\DocumentMapper;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use Illuminate\Database\Eloquent\Model;

/**
 * Compares authoritative SQL records against the FastSearch index and repairs drift (FS-177).
 */
final readonly class IndexReconciler
{
    public function __construct(
        private EngineInterface $engine,
        private ModelRegistry $registry,
        private DocumentMapper $mapper,
        private ?ScoutIndexSettings $scoutSettings = null,
        private ?ScoutModelMapper $scoutMapper = null,
    ) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @return array{
     *     model: string,
     *     index: string,
     *     database_records: int,
     *     indexed_records: int,
     *     missing_documents: int,
     *     obsolete_documents: int,
     *     repaired: bool
     * }
     */
    public function reconcile(string $modelClass, bool $repair = false, int $chunkSize = 500): array
    {
        $model = new $modelClass;
        $isFastSearchable = method_exists($model, 'fastSearchConfiguration');
        $indexName = $this->resolveIndexName($modelClass, $model, $isFastSearchable);
        $keyName = $model->getKeyName();
        $chunkSize = max(1, $chunkSize);

        /** @var array<string, bool> $dbIds */
        $dbIds = [];
        $model->newQuery()->select([$keyName])->chunkById($chunkSize, function ($rows) use (&$dbIds): void {
            /** @var Model $row */
            foreach ($rows as $row) {
                if (method_exists($row, 'shouldBeSearchable') && ! $row->shouldBeSearchable()) {
                    continue;
                }
                $key = $row->getKey();
                if (is_scalar($key) && (string) $key !== '') {
                    $dbIds[(string) $key] = true;
                }
            }
        });

        /** @var array<string, bool> $indexedIds */
        $indexedIds = [];
        $indexedCount = 0;

        try {
            $stats = $this->engine->stats($indexName);
            $indexedCount = is_int($stats['active_docs'] ?? null) ? $stats['active_docs'] : 0;

            $offset = 0;
            $pageLimit = 1000;
            if ($this->engine instanceof SocketEngine) {
                do {
                    $res = $this->engine->listIds($indexName, $offset, $pageLimit);
                    $ids = $res['ids'];
                    foreach ($ids as $id) {
                        $indexedIds[$id] = true;
                    }
                    $offset += count($ids);
                } while (count($ids) === $pageLimit && $offset < $res['total']);
            } else {
                do {
                    $res = $this->engine->search($indexName, '', 'contains', [], $pageLimit, [], false, [], $offset, true, false);
                    $ids = $res['ids'];
                    foreach ($ids as $id) {
                        $indexedIds[$id] = true;
                    }
                    $offset += count($ids);
                } while (count($ids) === $pageLimit && $offset < $res['total_candidates']);
            }
        } catch (FastSearchException) {
            $indexedCount = 0;
        }

        $missingIds = array_values(array_map('strval', array_diff(array_keys($dbIds), array_keys($indexedIds))));
        $obsoleteIds = array_values(array_map('strval', array_diff(array_keys($indexedIds), array_keys($dbIds))));

        $repaired = false;
        if ($repair && ($missingIds !== [] || $obsoleteIds !== [])) {
            if ($isFastSearchable) {
                $columns = $this->mapper->selectableColumns($model);
                $filterSchema = $this->mapper->filterSchema($model);
                $sortSchema = $this->mapper->sortSchema($model);
            } else {
                $columns = ['*'];
                $scoutSchema = $this->scoutSettings?->schemaFor($model, $indexName) ?? ['filter_schema' => [], 'sort_schema' => []];
                $filterSchema = $scoutSchema['filter_schema'];
                $sortSchema = $scoutSchema['sort_schema'];
            }

            foreach (array_chunk($missingIds, $chunkSize) as $chunk) {
                $records = $model->newQuery()->select($columns)->whereIn($keyName, $chunk)->get();
                $docs = [];
                /** @var Model $record */
                foreach ($records as $record) {
                    if ($isFastSearchable) {
                        $mapped = $this->mapper->map($record);
                    } elseif ($this->scoutMapper !== null) {
                        $mapped = $this->scoutMapper->map($record, $indexName);
                    } else {
                        throw new FastSearchException('ScoutModelMapper is required to reconcile Scout models.');
                    }

                    if ($mapped['id'] !== '') {
                        $docs[] = $mapped;
                    }
                }
                if ($docs !== []) {
                    if (! $isFastSearchable && $this->scoutMapper !== null) {
                        $filterSchema = $this->scoutMapper->inferBatchFilterSchema($model, $indexName, $docs);
                    }
                    $this->engine->indexBatch(
                        $indexName,
                        $docs,
                        $filterSchema,
                        $sortSchema,
                    );
                }
            }

            foreach (array_chunk($obsoleteIds, $chunkSize) as $delChunk) {
                $this->engine->deleteBatch($indexName, $delChunk);
            }

            if ($missingIds !== []) {
                if ($this->engine instanceof SocketEngine) {
                    $this->engine->commitAndConfirm($indexName);
                } else {
                    $this->engine->commit($indexName);
                }
            }

            $repaired = true;
        }

        return [
            'model' => $modelClass,
            'index' => $indexName,
            'database_records' => count($dbIds),
            'indexed_records' => $indexedCount,
            'missing_documents' => count($missingIds),
            'obsolete_documents' => count($obsoleteIds),
            'repaired' => $repaired,
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function resolveIndexName(string $modelClass, Model $model, bool $isFastSearchable): string
    {
        if ($isFastSearchable) {
            return $this->registry->indexNameFor($modelClass);
        }

        if ($this->scoutSettings !== null && method_exists($model, 'searchableAs')) {
            return $this->scoutSettings->indexNameFor($model);
        }

        if (method_exists($model, 'searchableAs')) {
            $name = $model->searchableAs();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return $this->registry->indexNameFor($modelClass);
    }
}
