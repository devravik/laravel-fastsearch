<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Support\BinaryVerifier;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Shared read-only diagnostic runner used by fastsearch:doctor and fastsearch:install --check.
 */
final class RequirementChecker
{
    public function __construct(
        private readonly PlatformDetector $platformDetector = new PlatformDetector,
        private readonly ExtensionChecker $extensionChecker = new ExtensionChecker,
        private readonly StorageChecker $storageChecker = new StorageChecker,
        private readonly BinaryVerifier $binaryVerifier = new BinaryVerifier,
    ) {}

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     status: string,
     *     blocking_failures: int,
     *     failures: int,
     *     warnings: int,
     *     passes: int,
     *     platform: array<string, mixed>,
     *     checks: array<int, RequirementResult>
     * }
     */
    public function run(
        FastSearchManager $manager,
        bool $requireEngineReady = true,
        array $overrides = [],
    ): array {
        $config = $manager->getConfig();
        $lifecycle = $manager->lifecycle();
        $platform = $this->platformDetector->detect(
            is_string($overrides['os'] ?? null) ? $overrides['os'] : null,
            is_string($overrides['arch'] ?? null) ? $overrides['arch'] : null,
        );

        /** @var array<int, RequirementResult> $checks */
        $checks = [];
        $checks[] = $this->platformDetector->check(
            is_string($overrides['os'] ?? null) ? $overrides['os'] : null,
            is_string($overrides['arch'] ?? null) ? $overrides['arch'] : null,
        );

        /** @var array{php_version?: string, extensions?: array<string, bool>, functions?: array<string, bool>, transports?: array<int, string>, scout_available?: bool} $extOverrides */
        $extOverrides = is_array($overrides['extension_overrides'] ?? null) ? $overrides['extension_overrides'] : [];
        foreach ($this->extensionChecker->check($extOverrides) as $result) {
            $checks[] = $result;
        }

        foreach ($this->storageChecker->checkReadOnly($config) as $result) {
            $checks[] = $result;
        }

        $checks[] = $this->checkBinary($lifecycle->getBinaryPath(), $lifecycle->isBinaryInstalled(), $requireEngineReady);
        $checks[] = $this->checkDaemonAndProtocol($lifecycle->health(), $lifecycle->getSocketPath(), $lifecycle->getLogFile(), $requireEngineReady);
        $checks = array_merge($checks, $this->checkSynchronization($manager, $config));

        return $this->summarize($platform, $checks);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{
     *     status: string,
     *     blocking_failures: int,
     *     failures: int,
     *     warnings: int,
     *     passes: int,
     *     platform: array<string, mixed>,
     *     checks: array<int, RequirementResult>
     * }
     */
    public function checkPrerequisites(FastSearchManager $manager, array $overrides = []): array
    {
        return $this->run($manager, false, $overrides);
    }

    private function checkBinary(string $binaryPath, bool $installed, bool $requireReady): RequirementResult
    {
        if (! $installed) {
            $summary = $binaryPath === ''
                ? 'FASTSEARCH_BINARY is not configured.'
                : sprintf('Native binary not found or not executable at %s.', $binaryPath);
            $remediation = 'Run php artisan fastsearch:install, or provide a verified local binary via --binary=/path/to/fastsearchd --sha256=<hash>.';

            return $requireReady
                ? RequirementResult::fail('engine', 'engine_binary', 'Native engine binary', $summary, $remediation, true, ['path' => $binaryPath])
                : RequirementResult::warn('engine', 'engine_binary', 'Native engine binary', $summary, $remediation, ['path' => $binaryPath]);
        }

        try {
            $this->binaryVerifier->verifyPlatformCompatibility($binaryPath);
        } catch (FastSearchException $e) {
            return RequirementResult::fail(
                'engine',
                'engine_binary',
                'Native engine binary',
                $e->getMessage(),
                'Install a fastsearchd binary matching this host OS and CPU architecture.',
                true,
                ['path' => $binaryPath],
            );
        }

        return RequirementResult::pass(
            'engine',
            'engine_binary',
            'Native engine binary',
            sprintf('installed (%s)', $binaryPath),
            ['path' => $binaryPath],
        );
    }

    /**
     * @param  array<string, mixed>  $health
     */
    private function checkDaemonAndProtocol(array $health, string $socketPath, string $logPath, bool $requireReady): RequirementResult
    {
        $running = (bool) ($health['running'] ?? false);
        if (! $running) {
            $resolvedLogPath = is_string($health['log'] ?? null) ? $health['log'] : $logPath;
            $summary = sprintf('FastSearch daemon is not reachable on %s.', $socketPath);
            $remediation = sprintf('Start the daemon with php artisan fastsearch:start (check %s if startup fails).', $resolvedLogPath);

            return $requireReady
                ? RequirementResult::fail('engine', 'engine_daemon', 'Engine daemon & protocol', $summary, $remediation, true, $health)
                : RequirementResult::warn('engine', 'engine_daemon', 'Engine daemon & protocol', $summary, $remediation, $health);
        }

        $protocol = $health['protocol_version'] ?? null;
        if ($protocol !== ProtocolFrame::VERSION) {
            return RequirementResult::fail(
                'engine',
                'engine_daemon',
                'Engine daemon & protocol',
                sprintf(
                    'Protocol version mismatch: daemon reported %s, expected %d.',
                    is_scalar($protocol) ? (string) $protocol : 'unknown',
                    ProtocolFrame::VERSION,
                ),
                'Reinstall a package-compatible fastsearchd binary with php artisan fastsearch:install and restart the daemon.',
                true,
                $health,
            );
        }

        $version = is_string($health['engine_version'] ?? null) ? $health['engine_version'] : 'unknown';
        $release = is_string($health['package_release'] ?? null) ? $health['package_release'] : null;
        $sha = is_string($health['git_sha'] ?? null) ? $health['git_sha'] : null;
        $exeDeleted = (bool) ($health['running_exe_deleted'] ?? false);

        if ($exeDeleted) {
            return RequirementResult::warn(
                'engine',
                'engine_daemon',
                'Engine daemon & protocol',
                sprintf('running stale binary replaced on disk (engine %s, protocol v%d)', $version, $protocol),
                'Restart the daemon with php artisan fastsearch:stop && php artisan fastsearch:start so the upgraded binary takes effect.',
                $health,
            );
        }

        if ($release === null || $release === '') {
            return RequirementResult::warn(
                'engine',
                'engine_daemon',
                'Engine daemon & protocol',
                sprintf('running outdated binary without build metadata (engine %s, protocol v%d)', $version, $protocol),
                'Upgrade and restart the native binary with php artisan fastsearch:install --force.',
                $health,
            );
        }

        $extra = ['release '.$release];
        if ($sha !== null && $sha !== '') {
            $extra[] = 'sha '.$sha;
        }
        $suffix = ', '.implode(', ', $extra);

        return RequirementResult::pass(
            'engine',
            'engine_daemon',
            'Engine daemon & protocol',
            sprintf('running (engine %s, protocol v%d%s)', $version, $protocol, $suffix),
            $health,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, RequirementResult>
     */
    private function checkSynchronization(FastSearchManager $manager, array $config): array
    {
        $results = [];
        $syncDriver = is_array($config['sync'] ?? null) && is_string($config['sync']['driver'] ?? null)
            ? $config['sync']['driver']
            : 'manual';

        if ($syncDriver === 'outbox') {
            try {
                DB::connection()->getPdo();
                $results[] = RequirementResult::pass('database', 'db_connection', 'Database connection', 'connected');
                if (Schema::hasTable(ChangeRepository::TABLE)) {
                    $results[] = RequirementResult::pass('sync', 'outbox_table', 'Outbox table', 'present');
                } else {
                    $results[] = RequirementResult::fail(
                        'sync',
                        'outbox_table',
                        'Outbox table',
                        sprintf('Sync driver is "outbox", but table "%s" has not been migrated.', ChangeRepository::TABLE),
                        'Run php artisan migrate to create the FastSearch outbox table.',
                        true,
                    );
                }
            } catch (Throwable $e) {
                $results[] = RequirementResult::fail(
                    'database',
                    'db_connection',
                    'Database connection',
                    'Database connection failed: '.$e->getMessage(),
                    'Verify DB_* environment variables and ensure your database server is reachable.',
                    true,
                );
            }
        } else {
            $results[] = RequirementResult::pass(
                'sync',
                'outbox_table',
                'Outbox table',
                sprintf('not required (sync driver: %s)', $syncDriver),
            );
        }

        $results[] = RequirementResult::pass(
            'application',
            'registered_models',
            'Registered FastSearch models',
            sprintf('%d configured', count($manager->registry()->all())),
        );

        return $results;
    }

    /**
     * @param  array<string, mixed>  $platform
     * @param  array<int, RequirementResult>  $checks
     * @return array{
     *     status: string,
     *     blocking_failures: int,
     *     failures: int,
     *     warnings: int,
     *     passes: int,
     *     platform: array<string, mixed>,
     *     checks: array<int, RequirementResult>
     * }
     */
    private function summarize(array $platform, array $checks): array
    {
        $passes = 0;
        $warnings = 0;
        $failures = 0;
        $blockingFailures = 0;

        foreach ($checks as $check) {
            if ($check->isPass()) {
                $passes++;
            } elseif ($check->isWarn()) {
                $warnings++;
            } elseif ($check->isFail()) {
                $failures++;
                if ($check->isBlocking()) {
                    $blockingFailures++;
                }
            }
        }

        $status = $blockingFailures > 0 || $failures > 0
            ? RequirementResult::STATUS_FAIL
            : ($warnings > 0 ? RequirementResult::STATUS_WARN : RequirementResult::STATUS_PASS);

        return [
            'status' => $status,
            'blocking_failures' => $blockingFailures,
            'failures' => $failures,
            'warnings' => $warnings,
            'passes' => $passes,
            'platform' => $platform,
            'checks' => $checks,
        ];
    }
}
