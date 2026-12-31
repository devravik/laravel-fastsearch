<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:doctor';

    /** @var string */
    protected $description = 'Run FastSearch installation and environment diagnostics';

    public function handle(FastSearchManager $manager): int
    {
        $lifecycle = $manager->lifecycle();
        $health = $lifecycle->health();
        $config = $manager->getConfig();
        $indexPath = is_string($config['index_path'] ?? null) ? $config['index_path'] : '';

        $this->line('PHP version:        '.PHP_VERSION);
        $this->line('Sockets extension:  '.(extension_loaded('sockets') ? 'loaded' : 'missing'));
        $this->line('mbstring extension: '.(extension_loaded('mbstring') ? 'loaded' : 'missing'));
        $this->line('Binary installed:   '.($lifecycle->isBinaryInstalled() ? 'yes' : 'no'));
        $this->line('Daemon running:     '.(($health['running'] ?? false) ? 'yes' : 'no'));
        $this->line('Index dir writable: '.($indexPath !== '' && is_dir($indexPath) && is_writable($indexPath) ? 'yes' : 'no'));
        $this->line('Outbox table:       '.(Schema::hasTable(ChangeRepository::TABLE) ? 'present' : 'not migrated'));
        $this->line('Registered models:  '.count($manager->registry()->all()));

        return self::SUCCESS;
    }
}
