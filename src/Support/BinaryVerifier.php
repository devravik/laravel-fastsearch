<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Support;

use DevRavik\FastSearch\Exceptions\FastSearchException;

/**
 * Verifies native engine binary integrity via SHA-256 before installation (FS-068).
 */
final readonly class BinaryVerifier
{
    public function verify(string $path, string $expectedSha256): void
    {
        $normalized = strtolower(trim($expectedSha256));
        if (preg_match('/^[a-f0-9]{64}$/', $normalized) !== 1) {
            throw new FastSearchException('Expected SHA-256 digest must be a 64-character hex string.');
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new FastSearchException('Native engine binary does not exist or is not readable.');
        }

        $actual = hash_file('sha256', $path);
        if (! is_string($actual) || ! hash_equals($normalized, strtolower($actual))) {
            throw new FastSearchException('Native engine binary SHA-256 checksum verification failed.');
        }
    }

    public function installVerified(string $sourcePath, string $destinationPath, string $expectedSha256): void
    {
        $this->verify($sourcePath, $expectedSha256);

        $dir = dirname($destinationPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new FastSearchException('Unable to create native engine installation directory.');
        }

        $tmpPath = $destinationPath.'.tmp.'.bin2hex(random_bytes(6));
        if (! @copy($sourcePath, $tmpPath)) {
            throw new FastSearchException('Failed to copy native engine binary.');
        }

        @chmod($tmpPath, 0755);

        if (! @rename($tmpPath, $destinationPath)) {
            @unlink($tmpPath);
            throw new FastSearchException('Failed to atomically install native engine binary.');
        }
    }
}
