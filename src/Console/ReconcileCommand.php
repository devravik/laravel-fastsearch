<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\IndexReconciler;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

final class ReconcileCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:reconcile
        {model? : Fully qualified Eloquent model class}
        {--all : Reconcile all registered FastSearch models}
        {--dry-run : Report drift without modifying the native index}
        {--repair : Index missing records and remove obsolete documents}';

    /** @var string */
    protected $description = 'Detect and repair drift between SQL records and FastSearch indexes';

    public function handle(FastSearchManager $manager, IndexReconciler $reconciler): int
    {
        $models = $this->resolveTargetModels($manager);
        if ($models === []) {
            $this->error('No FastSearch models specified or registered.');

            return self::FAILURE;
        }

        $repair = (bool) $this->option('repair') && ! (bool) $this->option('dry-run');
        $driftDetected = false;

        $this->line('FastSearch Index Reconciliation');
        $this->line(str_repeat('-', 40));

        foreach ($models as $modelClass) {
            $report = $reconciler->reconcile($modelClass, $repair);
            $hasDrift = $report['missing_documents'] > 0 || $report['obsolete_documents'] > 0;
            if ($hasDrift) {
                $driftDetected = true;
            }

            $this->line(sprintf('Model: %s (%s)', $report['model'], $report['index']));
            $this->line(sprintf('  Database records:   %d', $report['database_records']));
            $this->line(sprintf('  Indexed records:    %d', $report['indexed_records']));
            $this->line(sprintf('  Missing documents:  %d', $report['missing_documents']));
            $this->line(sprintf('  Obsolete documents: %d', $report['obsolete_documents']));
            $this->line(sprintf('  Status: %s', $report['repaired'] ? 'REPAIRED' : ($hasDrift ? 'REPAIR REQUIRED' : 'IN SYNC')));
        }

        return ($driftDetected && ! $repair) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, class-string<Model>>
     */
    private function resolveTargetModels(FastSearchManager $manager): array
    {
        if ((bool) $this->option('all')) {
            /** @var array<int, class-string<Model>> */
            return array_values($manager->registry()->all());
        }

        $arg = $this->argument('model');
        if (is_string($arg) && $arg !== '' && class_exists($arg) && is_subclass_of($arg, Model::class)) {
            return [$arg];
        }

        return [];
    }
}
