<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class DropCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:drop {model : Model class or index name}';

    /** @var string */
    protected $description = 'Delete a FastSearch index';

    public function handle(FastSearchManager $manager): int
    {
        $model = $this->argument('model');
        if (! is_string($model) || $model === '') {
            $this->error('Specify a model class or index name.');

            return self::FAILURE;
        }

        try {
            $manager->indexes()->drop($model);
            $this->info(sprintf('Dropped index for %s.', $model));

            return self::SUCCESS;
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
