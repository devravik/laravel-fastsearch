<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Support\BinaryVerifier;
use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:install
        {--binary= : Path to a local fastsearchd binary to verify and install}
        {--sha256= : Expected 64-char SHA-256 hex digest for --binary}
        {--force : Overwrite published config file}';

    /** @var string */
    protected $description = 'Prepare FastSearch storage, optionally install a checksum-verified local binary, and check health';

    public function handle(FastSearchManager $manager, BinaryVerifier $verifier): int
    {
        $lifecycle = $manager->lifecycle();
        $this->line(sprintf('Platform: %s (%s)', PHP_OS_FAMILY, php_uname('m')));

        $lifecycle->ensureDirectories();
        $this->info('Prepared FastSearch storage directories (mode 0700).');

        $sourceBinary = $this->option('binary');
        $sha256 = $this->option('sha256');

        if (is_string($sourceBinary) && $sourceBinary !== '') {
            if (! is_string($sha256) || trim($sha256) === '') {
                $this->error('Refusing to install binary without --sha256 checksum.');

                return self::FAILURE;
            }

            try {
                $verifier->installVerified($sourceBinary, $lifecycle->getBinaryPath(), $sha256);
                $this->info('Verified SHA-256 and installed fastsearchd.');
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $this->callSilent('vendor:publish', [
            '--tag' => 'fastsearch-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $health = $lifecycle->health();
        $this->line('Binary installed: '.(($health['binary_installed'] ?? false) ? 'yes' : 'no'));
        $this->line('Daemon running:   '.(($health['running'] ?? false) ? 'yes' : 'no'));
        $this->line('Next: add DevRavik\\FastSearch\\Concerns\\FastSearchable to your models, register them in config/fastsearch.php, and run php artisan fastsearch:index --all.');

        return self::SUCCESS;
    }
}
