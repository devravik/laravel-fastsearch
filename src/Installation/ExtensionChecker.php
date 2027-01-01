<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

use Illuminate\Foundation\Application;
use Laravel\Scout\EngineManager;

/**
 * Checks PHP version, Laravel version, required/optional extensions, and IPC transport availability.
 */
final class ExtensionChecker
{
    public const MIN_PHP_VERSION = '8.2.0';

    public function __construct(
        private readonly PlatformDetector $platformDetector = new PlatformDetector,
    ) {}

    /**
     * @param  array{
     *     php_version?: string,
     *     extensions?: array<string, bool>,
     *     functions?: array<string, bool>,
     *     transports?: array<int, string>,
     *     scout_available?: bool
     * }  $overrides
     * @return array<int, RequirementResult>
     */
    public function check(array $overrides = []): array
    {
        $platform = $this->platformDetector->detect();
        $phpVersion = $overrides['php_version'] ?? PHP_VERSION;
        $results = [];

        if (version_compare($phpVersion, self::MIN_PHP_VERSION, '>=')) {
            $results[] = RequirementResult::pass(
                'php',
                'php_version',
                'PHP version',
                $phpVersion,
            );
        } else {
            $results[] = RequirementResult::fail(
                'php',
                'php_version',
                'PHP version',
                sprintf('PHP %s is below the minimum supported version %s.', $phpVersion, self::MIN_PHP_VERSION),
                sprintf('Upgrade PHP to %s or newer (PHP 8.3+ recommended).', self::MIN_PHP_VERSION),
                true,
            );
        }

        $laravelVersion = defined(Application::class.'::VERSION') ? Application::VERSION : app()->version();
        $laravelMajor = (int) explode('.', $laravelVersion)[0];
        if ($laravelMajor >= 11 && $laravelMajor <= 13) {
            $results[] = RequirementResult::pass(
                'framework',
                'laravel_version',
                'Laravel version',
                $laravelVersion,
            );
        } else {
            $results[] = RequirementResult::fail(
                'framework',
                'laravel_version',
                'Laravel version',
                sprintf('Laravel %s is outside the supported 11.x–13.x range.', $laravelVersion),
                'Use Laravel 11.x, 12.x, or 13.x.',
                true,
            );
        }

        $hasMbstring = $overrides['extensions']['mbstring'] ?? extension_loaded('mbstring');
        if ($hasMbstring) {
            $results[] = RequirementResult::pass(
                'php',
                'ext_mbstring',
                'PHP mbstring extension',
                'loaded',
            );
        } else {
            $results[] = RequirementResult::fail(
                'php',
                'ext_mbstring',
                'PHP mbstring extension',
                'The required "mbstring" PHP extension is not loaded.',
                $this->platformDetector->remediationForExtension('mbstring', $platform['distro_family'], $platform['php_major_minor']),
                true,
            );
        }

        $transports = $overrides['transports'] ?? stream_get_transports();
        $hasStreamClient = $overrides['functions']['stream_socket_client'] ?? function_exists('stream_socket_client');
        $hasUnixTransport = in_array('unix', $transports, true);
        if ($hasStreamClient && $hasUnixTransport) {
            $results[] = RequirementResult::pass(
                'php',
                'unix_sockets',
                'Unix domain socket support',
                'stream_socket_client (unix://) available',
            );
        } else {
            $results[] = RequirementResult::fail(
                'php',
                'unix_sockets',
                'Unix domain socket support',
                'PHP stream_socket_client() with unix:// transport is unavailable.',
                'Ensure PHP stream sockets and the unix:// transport are enabled in your PHP build.',
                true,
            );
        }

        $hasExec = $overrides['functions']['exec'] ?? $this->isFunctionCallable('exec');
        if ($hasExec) {
            $results[] = RequirementResult::pass(
                'php',
                'func_exec',
                'Process execution (exec)',
                'available (optional for Artisan daemon start)',
            );
        } else {
            $results[] = RequirementResult::warn(
                'php',
                'func_exec',
                'Process execution (exec)',
                'exec() is disabled; fastsearch:start cannot spawn the daemon from PHP.',
                'Manage fastsearchd with systemd, Supervisor, or Docker, or remove exec from disable_functions.',
            );
        }

        $hasPosixKill = $overrides['functions']['posix_kill'] ?? $this->isFunctionCallable('posix_kill');
        if ($hasPosixKill) {
            $results[] = RequirementResult::pass(
                'php',
                'ext_posix',
                'PHP posix extension',
                'loaded (optional for fastsearch:stop)',
            );
        } else {
            $results[] = RequirementResult::warn(
                'php',
                'ext_posix',
                'PHP posix extension',
                'posix_kill() is unavailable; fastsearch:stop cannot send SIGTERM directly.',
                $this->platformDetector->remediationForExtension('posix', $platform['distro_family'], $platform['php_major_minor']).' Or supervise fastsearchd with systemd/Supervisor.',
            );
        }

        $hasFfi = $overrides['extensions']['ffi'] ?? extension_loaded('ffi');
        $results[] = RequirementResult::pass(
            'php',
            'ext_ffi',
            'PHP FFI extension',
            $hasFfi ? 'loaded (optional embedded mode available)' : 'not loaded (optional; Unix socket mode active)',
        );

        $scoutAvailable = $overrides['scout_available'] ?? class_exists(EngineManager::class);
        $results[] = RequirementResult::pass(
            'framework',
            'laravel_scout',
            'Laravel Scout',
            $scoutAvailable ? 'installed' : 'not installed (optional; required only for Scout mode)',
        );

        return $results;
    }

    private function isFunctionCallable(string $name): bool
    {
        if (! function_exists($name)) {
            return false;
        }

        $disabled = ini_get('disable_functions');
        if (! is_string($disabled) || trim($disabled) === '') {
            return true;
        }

        $list = array_map('trim', explode(',', $disabled));

        return ! in_array($name, $list, true);
    }
}
