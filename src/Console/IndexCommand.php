<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class IndexCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:index {model? : Model class or index name} {--all : Index all registered models}';

    /** @var string */
    protected $description = 'Build FastSearch index for one or all registered Eloquent models';

    public function handle(FastSearchManager $manager): int
    {
        $targets = [];

        if ($this->option('all')) {
            $targets = array_values($manager->registry()->all());
        } else {
            $model = $this->argument('model');
            if (! is_string($model) || $model === '') {
                $this->error('Specify a model class/index name or pass --all.');

                return self::FAILURE;
            }
            $targets[] = $model;
        }

        if ($targets === []) {
            $this->warn('No FastSearch models are registered.');

            return self::SUCCESS;
        }

        foreach ($targets as $target) {
            try {
                $count = $manager->indexes()->build($target);
                $this->info(sprintf('Indexed %d record(s) for %s.', $count, $target));
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
