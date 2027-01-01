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

    public function parseSha256Sums(string $checksumsBody, string $artifactName): string
    {
        $target = ltrim(trim($artifactName), './');
        foreach (preg_split('/\R+/', $checksumsBody) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (preg_match('/^([a-fA-F0-9]{64})\s+\*?(.+)$/', $trimmed, $matches) === 1) {
                $file = ltrim(trim($matches[2]), './');
                if ($file === $target || basename($file) === basename($target)) {
                    return strtolower($matches[1]);
                }
            }
        }

        throw new FastSearchException(sprintf('Artifact "%s" not found in SHA256SUMS manifest.', $artifactName));
    }

    public function verifyPlatformCompatibility(string $path): void
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new FastSearchException('Native engine binary does not exist or is not readable.');
        }

        if (PHP_OS_FAMILY !== 'Linux') {
            return;
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new FastSearchException('Unable to read native engine binary header.');
        }

        $header = fread($fh, 20);
        fclose($fh);

        if (! is_string($header) || strlen($header) < 20 || substr($header, 0, 4) !== "\x7fELF") {
            throw new FastSearchException('Native engine binary is not a valid Linux ELF executable.');
        }

        $eiClass = ord($header[4]);
        $eiData = ord($header[5]);
        if ($eiClass !== 2 || $eiData !== 1) {
            throw new FastSearchException('Native engine binary must be a 64-bit little-endian ELF executable.');
        }

        $machineUnpacked = unpack('v', substr($header, 18, 2));
        $eMachine = is_array($machineUnpacked) ? (int) ($machineUnpacked[1] ?? 0) : 0;

        $hostArch = strtolower(php_uname('m'));
        $expectedMachine = match ($hostArch) {
            'x86_64', 'amd64' => 0x3E,
            'aarch64', 'arm64' => 0xB7,
            default => null,
        };

        if ($expectedMachine !== null && $eMachine !== $expectedMachine) {
            throw new FastSearchException(sprintf(
                'Native engine binary architecture (ELF machine 0x%02X) does not match host architecture (%s).',
                $eMachine,
                $hostArch
            ));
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
