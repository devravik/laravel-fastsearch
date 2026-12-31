<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Query\QueryPlanner;
use Illuminate\Console\Command;

final class BenchmarkCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:benchmark
        {model : Model class or index name}
        {--query= : Search term to benchmark}
        {--iterations=50 : Number of timed iterations per strategy}';

    /** @var string */
    protected $description = 'Compare read-only SQL LIKE vs FastSearch IPC latency on a registered model';

    public function handle(FastSearchManager $manager): int
    {
        $modelInput = $this->argument('model');
        $query = $this->option('query');
        $iterations = max(1, min(1000, (int) $this->option('iterations')));

        if (! is_string($modelInput) || $modelInput === '') {
            $this->error('Specify a registered model class or index name.');

            return self::FAILURE;
        }

        if (! is_string($query) || trim($query) === '') {
            $this->error('Provide a non-empty --query term.');

            return self::FAILURE;
        }

        try {
            $modelClass = $manager->registry()->modelClassFor($modelInput);
            $indexName = $manager->registry()->indexNameFor($modelClass);
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $model = new $modelClass;
        $columns = $manager->registry()->configurationFor($model)['searchable'];
        if ($columns === []) {
            $this->error('Model has no configured searchable columns.');

            return self::FAILURE;
        }

        $keyName = $model->getKeyName();
        $sqlTimes = [];
        for ($i = 0; $i < $iterations; $i++) {
            $builder = $model->newQuery()->select([$keyName]);
            $manager->applyScopeWithStrategy($builder, $query, $columns, 'contains', QueryPlanner::STRATEGY_SQL_FALLBACK);
            $t0 = hrtime(true);
            $builder->get();
            $sqlTimes[] = (hrtime(true) - $t0) / 1e6;
        }

        $engineAvailable = $manager->engine()->isAvailable();
        $fsTimes = [];
        if ($engineAvailable) {
            for ($i = 0; $i < $iterations; $i++) {
                $t0 = hrtime(true);
                $manager->engine()->search($indexName, $query, 'contains', $columns, 5000);
                $fsTimes[] = (hrtime(true) - $t0) / 1e6;
            }
        }

        $sqlP50 = $this->percentile($sqlTimes, 0.50);
        $sqlP95 = $this->percentile($sqlTimes, 0.95);
        $this->line(sprintf('Model:      %s (%s)', $modelClass, $indexName));
        $this->line(sprintf('Iterations: %d', $iterations));
        $this->line(sprintf('SQL LIKE:   p50 %.3f ms / p95 %.3f ms', $sqlP50, $sqlP95));

        if ($engineAvailable) {
            $fsP50 = $this->percentile($fsTimes, 0.50);
            $fsP95 = $this->percentile($fsTimes, 0.95);
            $speedup = $sqlP50 / max(0.001, $fsP50);
            $this->line(sprintf('FastSearch: p50 %.3f ms / p95 %.3f ms (%.2fx vs SQL p50)', $fsP50, $fsP95, $speedup));
        } else {
            $this->warn('FastSearch daemon unavailable; skipped native IPC timing.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, float>  $values
     */
    private function percentile(array $values, float $p): float
    {
        sort($values);
        $idx = (int) floor((count($values) - 1) * $p);

        return $values[$idx];
    }
}
