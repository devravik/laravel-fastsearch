<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class ReindexCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:reindex {model : Model class or index name}';

    /** @var string */
    protected $description = 'Rebuild and replace a FastSearch index';

    public function handle(FastSearchManager $manager): int
    {
        $model = $this->argument('model');
        if (! is_string($model) || $model === '') {
            $this->error('Specify a model class or index name.');

            return self::FAILURE;
        }

        try {
            $count = $manager->indexes()->reindex($model);
            $this->info(sprintf('Reindexed %d record(s) for %s.', $count, $model));

            return self::SUCCESS;
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
