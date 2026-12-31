<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use Illuminate\Console\Command;

final class StatsCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:stats {model? : Optional model class or index name}';

    /** @var string */
    protected $description = 'Display FastSearch engine or index statistics';

    public function handle(FastSearchManager $manager): int
    {
        $model = $this->argument('model');
        $target = is_string($model) && $model !== '' ? $model : null;

        try {
            $stats = $manager->indexes()->stats($target);
            foreach ($stats as $key => $value) {
                $display = is_scalar($value) ? (string) $value : (string) json_encode($value);
                $this->line(sprintf('%s: %s', $key, $display));
            }

            return self::SUCCESS;
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
