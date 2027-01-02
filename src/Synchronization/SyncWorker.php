<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\DocumentMapper;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use Illuminate\Database\Eloquent\Model;

/**
 * Processes pending outbox changes idempotently by re-reading authoritative
 * records from SQL before updating the native index (ADR-004, ADR-005).
 */
final readonly class SyncWorker
{
    private int $maxAttempts;

    public function __construct(
        private ChangeRepository $changes,
        private EngineInterface $engine,
        private ModelRegistry $registry,
        private DocumentMapper $mapper,
        int $maxAttempts = 5
    ) {
        $this->maxAttempts = max(1, $maxAttempts);
    }

    /**
     * @return array{processed: int, upserted: int, deleted: int, failed: int}
     */
    public function process(int $limit = 500): array
    {
        $rows = $this->changes->pending($limit, $this->maxAttempts);
        if ($rows->isEmpty()) {
            return [
                'processed' => 0,
                'upserted' => 0,
                'deleted' => 0,
                'failed' => 0,
            ];
        }

        /** @var array<string, array{change_ids: array<int, int>, record_ids: array<int, string>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, index_name: string, record_id: string} $row */
            $indexName = (string) $row->index_name;
            $changeId = (int) $row->id;
            $recordId = (string) $row->record_id;

            if (! isset($grouped[$indexName])) {
                $grouped[$indexName] = ['change_ids' => [], 'record_ids' => []];
            }

            $grouped[$indexName]['change_ids'][] = $changeId;
            $grouped[$indexName]['record_ids'][$recordId] = $recordId;
        }

        $processed = 0;
        $upserted = 0;
        $deleted = 0;
        $failed = 0;

        foreach ($grouped as $indexName => $batch) {
            $changeIds = $batch['change_ids'];
            $recordIds = array_values($batch['record_ids']);

            try {
                $modelClass = $this->registry->modelClassFor($indexName);
                $model = new $modelClass;
                $keyName = $model->getKeyName();
                $columns = $this->mapper->selectableColumns($model);

                $records = $model->newQuery()
                    ->select($columns)
                    ->whereIn($keyName, $recordIds)
                    ->get();

                $documents = [];
                $foundIds = [];

                /** @var Model $record */
                foreach ($records as $record) {
                    $doc = $this->mapper->map($record);
                    if ($doc['id'] !== '') {
                        $documents[] = $doc;
                        $foundIds[$doc['id']] = true;
                    }
                }

                $deleteIds = [];
                foreach ($recordIds as $recordId) {
                    if (! isset($foundIds[$recordId])) {
                        $deleteIds[] = $recordId;
                    }
                }

                $config = $this->registry->configurationFor($model);

                if ($documents !== []) {
                    $this->engine->indexBatch(
                        $indexName,
                        $documents,
                        $config['filterable_types'],
                        $config['sortable_types'],
                    );
                }

                if ($deleteIds !== []) {
                    $this->engine->deleteBatch($indexName, $deleteIds);
                }

                if ($this->engine instanceof SocketEngine) {
                    $this->engine->commitAndConfirm($indexName);
                } else {
                    $this->engine->commit($indexName);
                }
                $this->changes->acknowledge($changeIds);

                $processed += count($changeIds);
                $upserted += count($documents);
                $deleted += count($deleteIds);
            } catch (FastSearchException $e) {
                $this->changes->markFailed($changeIds, $e->getMessage());
                $failed += count($changeIds);
            }
        }

        return [
            'processed' => $processed,
            'upserted' => $upserted,
            'deleted' => $deleted,
            'failed' => $failed,
        ];
    }
}
