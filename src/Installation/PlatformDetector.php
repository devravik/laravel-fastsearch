<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

/**
 * Detects OS, CPU architecture, Linux distribution family, and OS-specific remediation commands.
 */
final class PlatformDetector
{
    public const SUPPORTED_OS = 'Linux';

    /** @var array<string, string> */
    private const ARCH_ALIASES = [
        'x86_64' => 'x86_64',
        'amd64' => 'x86_64',
        'aarch64' => 'aarch64',
        'arm64' => 'aarch64',
    ];

    /**
     * @return array{
     *     os: string,
     *     arch: string,
     *     normalized_arch: string|null,
     *     platform_key: string|null,
     *     distro: string,
     *     distro_family: string,
     *     php_version: string,
     *     php_major_minor: string,
     *     supported: bool,
     *     reason: string|null
     * }
     */
    public function detect(?string $osOverride = null, ?string $archOverride = null, ?string $osReleasePath = '/etc/os-release'): array
    {
        $os = $osOverride ?? PHP_OS_FAMILY;
        $rawArch = strtolower(trim($archOverride ?? php_uname('m')));
        $normalizedArch = self::ARCH_ALIASES[$rawArch] ?? null;
        $distro = $this->detectDistro($osReleasePath);

        $supported = $os === self::SUPPORTED_OS && $normalizedArch !== null;
        $reason = null;
        if ($os !== self::SUPPORTED_OS) {
            $reason = sprintf('Operating system "%s" is not supported; prebuilt FastSearch binaries require Linux.', $os);
        } elseif ($normalizedArch === null) {
            $reason = sprintf('CPU architecture "%s" is not supported; supported architectures are x86_64 and aarch64.', $rawArch);
        }

        return [
            'os' => $os,
            'arch' => $rawArch,
            'normalized_arch' => $normalizedArch,
            'platform_key' => $supported ? 'linux-'.$normalizedArch : null,
            'distro' => $distro['id'],
            'distro_family' => $distro['family'],
            'php_version' => PHP_VERSION,
            'php_major_minor' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            'supported' => $supported,
            'reason' => $reason,
        ];
    }

    public function check(?string $osOverride = null, ?string $archOverride = null, ?string $osReleasePath = '/etc/os-release'): RequirementResult
    {
        $info = $this->detect($osOverride, $archOverride, $osReleasePath);

        if ($info['supported']) {
            return RequirementResult::pass(
                'system',
                'platform',
                'Platform',
                sprintf('%s %s', $info['os'], (string) $info['normalized_arch']),
                $info,
            );
        }

        $remediation = 'Run FastSearch inside a Linux x86_64 or aarch64 environment (e.g. a Linux server, WSL2, or Linux Docker container).';

        return RequirementResult::fail(
            'system',
            'platform',
            'Platform',
            (string) $info['reason'],
            $remediation,
            true,
            $info,
        );
    }

    public function remediationForExtension(string $extension, ?string $distroFamily = null, ?string $phpMajorMinor = null): string
    {
        $family = $distroFamily ?? $this->detectDistro()['family'];
        $ver = $phpMajorMinor ?? (PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION);
        $shortVer = str_replace('.', '', $ver);

        return match ($family) {
            'debian' => sprintf('Install php%s-%s (for example: sudo apt-get update && sudo apt-get install -y php%s-%s).', $ver, $extension, $ver, $extension),
            'rhel' => sprintf('Install php-%s using your package manager (for example: sudo dnf install -y php-%s).', $extension, $extension),
            'alpine' => sprintf('Install php%s-%s using apk (for example: apk add --no-cache php%s-%s).', $shortVer, $extension, $shortVer, $extension),
            default => sprintf('Install and enable the PHP "%s" extension for PHP %s via your OS package manager or container image.', $extension, $ver),
        };
    }

    /**
     * @return array{id: string, family: string}
     */
    private function detectDistro(?string $osReleasePath = '/etc/os-release'): array
    {
        if ($osReleasePath === null || ! is_file($osReleasePath) || ! is_readable($osReleasePath)) {
            return ['id' => 'unknown', 'family' => 'generic'];
        }

        $contents = @file_get_contents($osReleasePath);
        if (! is_string($contents)) {
            return ['id' => 'unknown', 'family' => 'generic'];
        }

        $id = 'unknown';
        $idLike = '';
        foreach (explode("\n", $contents) as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, 'ID=')) {
                $id = strtolower(trim(substr($trimmed, 3), " \t\"'"));
            } elseif (str_starts_with($trimmed, 'ID_LIKE=')) {
                $idLike = strtolower(trim(substr($trimmed, 8), " \t\"'"));
            }
        }

        $combined = $id.' '.$idLike;
        if (str_contains($combined, 'ubuntu') || str_contains($combined, 'debian')) {
            return ['id' => $id, 'family' => 'debian'];
        }
        if (str_contains($combined, 'alpine')) {
            return ['id' => $id, 'family' => 'alpine'];
        }
        if (str_contains($combined, 'rhel') || str_contains($combined, 'fedora') || str_contains($combined, 'centos') || str_contains($combined, 'rocky') || str_contains($combined, 'alma')) {
            return ['id' => $id, 'family' => 'rhel'];
        }

        return ['id' => $id, 'family' => 'generic'];
    }
}
