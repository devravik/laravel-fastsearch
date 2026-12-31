<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class VerifyCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:verify {model? : Model class or index name (omit for all)}';

    /** @var string */
    protected $description = 'Verify FastSearch index segment headers, lengths, and checksums';

    public function handle(FastSearchManager $manager): int
    {
        $model = $this->argument('model');
        $targets = is_string($model) && $model !== ''
            ? [$model]
            : array_keys($manager->registry()->all());

        foreach ($targets as $target) {
            try {
                $manager->indexes()->verify($target);
                $this->info(sprintf('Verified index %s.', $target));
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
