<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class CompactCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:compact {model? : Model class or index name (omit for all)}';

    /** @var string */
    protected $description = 'Compact FastSearch index segments and reclaim tombstones';

    public function handle(FastSearchManager $manager): int
    {
        $model = $this->argument('model');
        $targets = is_string($model) && $model !== ''
            ? [$model]
            : array_keys($manager->registry()->all());

        foreach ($targets as $target) {
            try {
                $manager->indexes()->compact($target);
                $this->info(sprintf('Compacted index %s.', $target));
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
