<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class StatusCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:status';

    /** @var string */
    protected $description = 'Display FastSearch engine health, registered models, and sync status';

    public function handle(FastSearchManager $manager, ChangeRepository $changes): int
    {
        $health = $manager->lifecycle()->health();
        $running = (bool) ($health['running'] ?? false);

        $this->line('Laravel FastSearch');
        $this->line('Engine status:     '.($running ? 'Running' : 'Unavailable (SQL fallback active)'));
        $this->line('Engine version:    '.(is_string($health['engine_version'] ?? null) ? $health['engine_version'] : 'unknown'));
        $this->line('Mode:              Unix socket');
        $this->line('Registered models: '.count($manager->registry()->all()));

        if (Schema::hasTable(ChangeRepository::TABLE)) {
            $pending = $changes->pendingCount();
            $failed = $changes->failedCount();
            $lag = $changes->lagSeconds();
            $this->line('Pending changes:   '.$pending);
            $this->line('Failed changes:    '.$failed);
            $this->line('Indexing lag:      '.($lag !== null ? sprintf('%.1f seconds', $lag) : '0.0 seconds'));
        }

        return self::SUCCESS;
    }
}
