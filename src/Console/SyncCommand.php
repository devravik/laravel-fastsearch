<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Synchronization\SyncWorker;
use Illuminate\Console\Command;

final class SyncCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:sync {--limit=500 : Maximum pending changes to process}';

    /** @var string */
    protected $description = 'Process pending FastSearch outbox synchronization changes';

    public function handle(SyncWorker $worker): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $summary = $worker->process($limit);

        $this->info(sprintf(
            'Processed %d change(s) (upserted: %d, deleted: %d, failed: %d).',
            $summary['processed'],
            $summary['upserted'],
            $summary['deleted'],
            $summary['failed']
        ));

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
