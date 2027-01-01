<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Installation\EngineInstaller;
use DevRavik\FastSearch\Installation\RequirementChecker;
use DevRavik\FastSearch\Installation\RequirementResult;
use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:install
        {--check : Validate installation prerequisites without modifying files}
        {--no-start : Install and configure without starting the FastSearch daemon}
        {--binary= : Path to a local fastsearchd binary for offline installation}
        {--url= : Remote URL to download the fastsearchd binary}
        {--checksums-url= : Remote URL to a SHA256SUMS.txt file}
        {--sha256= : Expected SHA-256 hex digest for verification}
        {--repository= : GitHub repository (owner/name) for release lookup}
        {--release-tag= : Explicit release tag to resolve}
        {--skip-platform-check : Skip ELF64 host architecture verification}
        {--force : Overwrite existing configuration and binary}';

    /** @var string */
    protected $description = 'Install and verify the Laravel FastSearch native engine';

    public function handle(
        FastSearchManager $manager,
        RequirementChecker $checker,
        EngineInstaller $installer,
    ): int {
        $this->line('Laravel FastSearch Installer');
        $this->line(str_repeat('-', 40));

        if ((bool) $this->option('check')) {
            $report = $checker->checkPrerequisites($manager);
            $this->renderResults($report['checks']);
            $this->renderRemediations($report['checks']);

            if ($report['blocking_failures'] > 0) {
                $this->error('Prerequisite check failed.');

                return self::FAILURE;
            }

            $this->info('Prerequisite check passed.');

            return self::SUCCESS;
        }

        $result = $installer->install($manager, [
            'binary' => $this->stringOption('binary'),
            'url' => $this->stringOption('url'),
            'checksums_url' => $this->stringOption('checksums-url'),
            'sha256' => $this->stringOption('sha256'),
            'repository' => $this->stringOption('repository'),
            'release_tag' => $this->stringOption('release-tag'),
            'skip_platform_check' => (bool) $this->option('skip-platform-check'),
            'force' => (bool) $this->option('force'),
            'no_start' => (bool) $this->option('no-start'),
        ]);

        $this->renderResults($result['steps']);

        if (! $result['ok']) {
            $this->newLine();
            $this->error('Installation cannot continue.');
            $this->renderRemediations($result['steps']);
            $this->line('After resolving these issues, run:');
            $this->line('  php artisan fastsearch:doctor');
            $this->line('  php artisan fastsearch:install');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Installation completed successfully.');
        $this->newLine();
        $this->line('Next steps:');
        $this->line('  1. Set SCOUT_DRIVER=fastsearch in .env');
        $this->line('  2. Add the Laravel\Scout\Searchable trait to your model');
        $this->line('  3. Run php artisan scout:import "App\\Models\\Product"');
        $this->newLine();
        $this->line('Run php artisan fastsearch:doctor for full diagnostics.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, RequirementResult>  $results
     */
    private function renderResults(array $results): void
    {
        foreach ($results as $result) {
            $tag = match ($result->status) {
                RequirementResult::STATUS_PASS => '<fg=green>PASS</>',
                RequirementResult::STATUS_WARN => '<fg=yellow>WARN</>',
                default => '<fg=red>FAIL</>',
            };

            $this->line(sprintf('  %s  %s: %s', $tag, $result->label, $result->summary));
        }
    }

    /**
     * @param  array<int, RequirementResult>  $results
     */
    private function renderRemediations(array $results): void
    {
        $items = array_values(array_filter(
            $results,
            static fn (RequirementResult $r): bool => ! $r->isPass() && $r->remediation !== null && $r->remediation !== '',
        ));

        if ($items === []) {
            return;
        }

        $this->newLine();
        $this->line('How to resolve:');
        foreach ($items as $item) {
            $this->line(sprintf('  %s: %s', $item->label, (string) $item->remediation));
        }
        $this->newLine();
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
