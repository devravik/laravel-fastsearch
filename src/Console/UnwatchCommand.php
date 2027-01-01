<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\TriggerManager;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final class UnwatchCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:unwatch
        {model? : Fully qualified Eloquent model class}
        {--all : Remove MySQL change-capture triggers for all registered models}';

    /** @var string */
    protected $description = 'Remove FastSearch MySQL change-capture triggers';

    public function handle(FastSearchManager $manager, TriggerManager $triggers): int
    {
        $models = $this->resolveTargetModels($manager);
        if ($models === []) {
            $this->error('No FastSearch models specified or registered.');

            return self::FAILURE;
        }

        foreach ($models as $modelClass) {
            try {
                $removed = $triggers->remove($modelClass);
                $this->info(sprintf(
                    'Removed triggers from "%s": %s',
                    $removed['table'],
                    implode(', ', $removed['removed']),
                ));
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
