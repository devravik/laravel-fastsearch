<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\TriggerManager;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final class WatchCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:watch
        {model? : Fully qualified Eloquent model class}
        {--all : Install MySQL change-capture triggers for all registered models}
        {--inspect : Inspect existing triggers without modifying the database}';

    /** @var string */
    protected $description = 'Install or inspect MySQL triggers for bulk/direct SQL change capture';

    public function handle(FastSearchManager $manager, TriggerManager $triggers): int
    {
        $models = $this->resolveTargetModels($manager);
        if ($models === []) {
            $this->error('No FastSearch models specified or registered.');

            return self::FAILURE;
        }

        $inspectOnly = (bool) $this->option('inspect');

        foreach ($models as $modelClass) {
            try {
                if ($inspectOnly) {
                    $status = $triggers->inspect($modelClass);
                    $this->line(sprintf(
                        '%s (table %s, index %s): installed=[%s], missing=[%s]',
                        $modelClass,
                        $status['table'],
                        $status['index'],
                        implode(', ', $status['installed']),
                        implode(', ', $status['missing']),
                    ));
                } else {
                    $installed = $triggers->install($modelClass);
                    $this->info(sprintf(
                        'Installed triggers on "%s" (%s): %s',
                        $installed['table'],
                        $installed['index'],
                        implode(', ', $installed['triggers']),
                    ));
                }
            } catch (Throwable $e) {
                $this->error($modelClass.': '.$e->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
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
