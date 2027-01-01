<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Single-commit streaming bulk import for Laravel Scout Searchable and FastSearchable models.
 */
final class ImportCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:import
        {model : Fully qualified Eloquent model class}
        {--chunk=2000 : Records per index_batch call (1-4000)}
        {--fresh : Drop the existing FastSearch index before importing}';

    /** @var string */
    protected $description = 'Stream and index an Eloquent or Scout model with a single confirmed commit';

    public function handle(
        FastSearchManager $manager,
        EngineInterface $engine,
        ScoutIndexSettings $scoutSettings,
        ScoutModelMapper $scoutMapper,
    ): int {
        $modelClass = $this->argument('model');
        if (! is_string($modelClass) || $modelClass === '' || ! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            $this->error('Provide a valid Eloquent model class.');

            return self::FAILURE;
        }

        $chunkSize = max(1, min(4000, (int) $this->option('chunk')));

        // If registered as a FastSearchable model, delegate to IndexBuilder::build() (single commit)
        if (in_array($modelClass, $manager->registry()->all(), true)) {
            if ((bool) $this->option('fresh')) {
                try {
                    $engine->dropIndex($manager->registry()->indexNameFor($modelClass));
                } catch (FastSearchException) {
                    // Ignore missing index
                }
            }

            $t0 = hrtime(true);
            $count = $manager->indexes()->build($modelClass);
            $elapsedSec = (hrtime(true) - $t0) / 1e9;
            $this->info(sprintf('Imported %d record(s) for %s in %.2fs.', $count, $modelClass, $elapsedSec));

            return self::SUCCESS;
        }

        /** @var Model $modelInstance */
        $modelInstance = new $modelClass;
        $indexName = $scoutSettings->indexNameFor($modelInstance);
        $schema = $scoutSettings->schemaFor($modelInstance, $indexName);

        if ((bool) $this->option('fresh')) {
            try {
                $engine->dropIndex($indexName);
            } catch (FastSearchException) {
                // Ignore missing index
            }
        }

        $t0 = hrtime(true);
        $total = 0;

        /** @var Builder<Model> $query */
        $query = $modelInstance->newQuery()->orderBy($modelInstance->getKeyName());
        $query->chunk($chunkSize, function (EloquentCollection $models) use (
            $engine,
            $scoutMapper,
            $modelInstance,
            $indexName,
            $schema,
            &$total,
        ): void {
            $documents = [];
            /** @var Model $model */
            foreach ($models as $model) {
                if (method_exists($model, 'shouldBeSearchable') && ! $model->shouldBeSearchable()) {
                    continue;
                }
                $doc = $scoutMapper->map($model, $indexName);
                if ($doc['id'] !== '') {
                    $documents[] = $doc;
                }
            }

            if ($documents === []) {
                return;
            }

            $filterSchema = $scoutMapper->inferBatchFilterSchema($modelInstance, $indexName, $documents);
            $engine->indexBatch($indexName, $documents, $filterSchema, $schema['sort_schema']);
            $total += count($documents);
        });

        if ($total > 0) {
            if ($engine instanceof SocketEngine) {
                $engine->commitAndConfirm($indexName);
            } else {
                $engine->commit($indexName);
            }
        }

        $elapsedSec = (hrtime(true) - $t0) / 1e9;
        $this->info(sprintf('Imported %d record(s) into "%s" in %.2fs (single commit).', $total, $indexName, $elapsedSec));

        return self::SUCCESS;
    }
}
