<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class StartCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:start';

    /** @var string */
    protected $description = 'Start the local FastSearch native daemon';

    public function handle(FastSearchManager $manager): int
    {
        try {
            $manager->lifecycle()->start();
            $this->info('FastSearch daemon start requested.');

            return self::SUCCESS;
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
