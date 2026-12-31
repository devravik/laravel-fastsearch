<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class StopCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:stop';

    /** @var string */
    protected $description = 'Stop the local FastSearch native daemon';

    public function handle(FastSearchManager $manager): int
    {
        $stopped = $manager->lifecycle()->stop();
        $this->info($stopped ? 'FastSearch daemon stopped.' : 'FastSearch daemon was not running.');

        return self::SUCCESS;
    }
}
