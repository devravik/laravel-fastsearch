<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

/**
 * Validates and prepares FastSearch index, binary, socket, and log directories.
 */
final class StorageChecker
{
    /**
     * Linux struct sockaddr_un.sun_path is 108 bytes including NUL terminator.
     */
    public const MAX_UNIX_SOCKET_PATH_BYTES = 107;

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, RequirementResult>
     */
    public function checkReadOnly(array $config): array
    {
        $results = [];

        foreach ($this->directoriesFromConfig($config) as $key => [$label, $dir]) {
            $results[] = $this->inspectDirectory($key, $label, $dir);
        }

        $results[] = $this->checkSocketPathLength($config);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, RequirementResult>
     */
    public function prepareDirectories(array $config): array
    {
        $results = [];

        foreach ($this->directoriesFromConfig($config) as $key => [$label, $dir]) {
            if ($dir === '') {
                $results[] = RequirementResult::fail(
                    'storage',
                    $key,
                    $label,
                    sprintf('%s path is not configured.', $label),
                    'Set the corresponding FASTSEARCH_* path in .env or config/fastsearch.php.',
                );

                continue;
            }

            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $results[] = RequirementResult::fail(
                    'storage',
                    $key,
                    $label,
                    sprintf('Failed to create %s directory: %s', strtolower($label), $dir),
                    sprintf('Ensure the parent directory is writable by the current user or create "%s" manually with writable permissions.', $dir),
                );

                continue;
            }

            if (! is_writable($dir)) {
                $results[] = RequirementResult::fail(
                    'storage',
                    $key,
                    $label,
                    sprintf('%s directory is not writable: %s', $label, $dir),
                    sprintf('Grant write permission on "%s" to your Laravel application user (for example: chmod 775 "%s").', $dir, $dir),
                );

                continue;
            }

            $results[] = RequirementResult::pass(
                'storage',
                $key,
                $label,
                sprintf('writable (%s)', $dir),
                ['path' => $dir],
            );
        }

        $results[] = $this->checkSocketPathLength($config);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, array{0: string, 1: string}>
     */
    private function directoriesFromConfig(array $config): array
    {
        $binaryPath = is_string($config['binary'] ?? null) ? $config['binary'] : '';
        $socketPath = is_string($config['socket'] ?? null) ? $config['socket'] : '';
        $indexPath = is_string($config['index_path'] ?? null) ? $config['index_path'] : '';

        $socketDir = $socketPath !== '' ? dirname($socketPath) : '';
        $logDir = $indexPath !== '' ? dirname($indexPath).'/logs' : '';

        return [
            'dir_engine' => ['Engine directory', $binaryPath !== '' ? dirname($binaryPath) : ''],
            'dir_index' => ['Index directory', $indexPath],
            'dir_socket' => ['Socket directory', $socketDir],
            'dir_log' => ['Log directory', $logDir],
        ];
    }

    private function inspectDirectory(string $key, string $label, string $dir): RequirementResult
    {
        if ($dir === '') {
            return RequirementResult::fail(
                'storage',
                $key,
                $label,
                sprintf('%s path is not configured.', $label),
                'Set the corresponding FASTSEARCH_* path in .env or config/fastsearch.php.',
            );
        }

        if (is_dir($dir)) {
            if (is_writable($dir)) {
                return RequirementResult::pass('storage', $key, $label, sprintf('writable (%s)', $dir), ['path' => $dir]);
            }

            return RequirementResult::fail(
                'storage',
                $key,
                $label,
                sprintf('%s directory is not writable: %s', $label, $dir),
                sprintf('Grant write permission on "%s" to your Laravel application user.', $dir),
                true,
                ['path' => $dir],
            );
        }

        $ancestor = $this->nearestExistingAncestor($dir);
        if ($ancestor !== null && is_writable($ancestor)) {
            return RequirementResult::warn(
                'storage',
                $key,
                $label,
                sprintf('not created yet (%s); parent "%s" is writable', $dir, $ancestor),
                'Run php artisan fastsearch:install to create FastSearch storage directories.',
                ['path' => $dir, 'ancestor' => $ancestor],
            );
        }

        return RequirementResult::fail(
            'storage',
            $key,
            $label,
            sprintf('%s directory does not exist and parent is not writable: %s', $label, $dir),
            sprintf('Create "%s" and grant write permission to your Laravel application user.', $dir),
            true,
            ['path' => $dir],
        );
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function checkSocketPathLength(array $config): RequirementResult
    {
        $socketPath = is_string($config['socket'] ?? null) ? $config['socket'] : '';
        if ($socketPath === '') {
            return RequirementResult::fail(
                'storage',
                'socket_path',
                'Socket path',
                'FASTSEARCH_SOCKET is empty.',
                'Configure a valid Unix socket path in config/fastsearch.php or FASTSEARCH_SOCKET.',
            );
        }

        $bytes = strlen($socketPath);
        if ($bytes > self::MAX_UNIX_SOCKET_PATH_BYTES) {
            return RequirementResult::fail(
                'storage',
                'socket_path',
                'Socket path length',
                sprintf('Socket path is %d bytes (Unix domain socket limit is %d bytes): %s', $bytes, self::MAX_UNIX_SOCKET_PATH_BYTES, $socketPath),
                'Set FASTSEARCH_SOCKET in .env to a shorter path such as /run/fastsearch/engine.sock or /tmp/fastsearch.sock.',
            );
        }

        return RequirementResult::pass(
            'storage',
            'socket_path',
            'Socket path length',
            sprintf('%d / %d bytes', $bytes, self::MAX_UNIX_SOCKET_PATH_BYTES),
            ['path' => $socketPath, 'bytes' => $bytes],
        );
    }

    private function nearestExistingAncestor(string $path): ?string
    {
        $current = $path;
        while ($current !== '' && $current !== '.' && $current !== '/') {
            if (file_exists($current)) {
                return is_dir($current) ? $current : null;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }

        return is_dir('/') ? '/' : null;
    }
}
