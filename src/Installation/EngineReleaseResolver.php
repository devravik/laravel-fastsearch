<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

use Composer\InstalledVersions;
use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Support\BinaryVerifier;

/**
 * Resolves package-compatible engine release URLs, checksum manifests, and platform artifacts.
 */
final class EngineReleaseResolver
{
    public const PACKAGE_NAME = 'devravik/laravel-fastsearch';

    public const DEFAULT_REPOSITORY = 'devravik/laravel-fastsearch';

    public const MANIFEST_FILENAME = 'fastsearch-engine-manifest.json';

    public const CHECKSUMS_FILENAME = 'SHA256SUMS.txt';

    public function __construct(
        private readonly BinaryVerifier $binaryVerifier = new BinaryVerifier,
    ) {}

    public function resolvePackageVersion(): ?string
    {
        if (! class_exists(InstalledVersions::class) || ! InstalledVersions::isInstalled(self::PACKAGE_NAME)) {
            return null;
        }

        return InstalledVersions::getPrettyVersion(self::PACKAGE_NAME);
    }

    public function resolveReleaseTag(?string $packageVersion = null): string
    {
        $version = $packageVersion ?? $this->resolvePackageVersion();
        if ($version === null || $version === '' || str_starts_with($version, 'dev-') || str_contains($version, '@dev')) {
            return 'latest';
        }

        return str_starts_with($version, 'v') ? $version : 'v'.$version;
    }

    public function baseDownloadUrl(?string $repository = null, ?string $releaseTag = null): string
    {
        $repo = trim($repository ?: self::DEFAULT_REPOSITORY, '/');
        $tag = $releaseTag ?: $this->resolveReleaseTag();

        if ($tag === 'latest') {
            return sprintf('https://github.com/%s/releases/latest/download', $repo);
        }

        return sprintf('https://github.com/%s/releases/download/%s', $repo, $tag);
    }

    public function artifactFilename(string $platformKey): string
    {
        return 'fastsearchd-'.$platformKey;
    }

    /**
     * @return array{version: string, protocol_version: int, filename: string, sha256: string}
     */
    public function parseManifest(
        string $manifestJson,
        string $platformKey,
        int $expectedProtocolVersion = ProtocolFrame::VERSION,
    ): array {
        $decoded = json_decode($manifestJson, true);
        if (! is_array($decoded)) {
            throw new FastSearchException('Release manifest is not valid JSON.');
        }

        $protocolVersion = $decoded['protocol_version'] ?? null;
        if (! is_int($protocolVersion)) {
            throw new FastSearchException('Release manifest is missing an integer protocol_version.');
        }

        if ($protocolVersion !== $expectedProtocolVersion) {
            throw new FastSearchException(sprintf(
                'Release manifest protocol_version (%d) is incompatible with this package (expected %d).',
                $protocolVersion,
                $expectedProtocolVersion,
            ));
        }

        $artifacts = $decoded['artifacts'] ?? null;
        if (! is_array($artifacts) || ! is_array($artifacts[$platformKey] ?? null)) {
            throw new FastSearchException(sprintf(
                'Release manifest does not contain an artifact for platform "%s".',
                $platformKey,
            ));
        }

        /** @var array<string, mixed> $artifact */
        $artifact = $artifacts[$platformKey];
        $filename = $artifact['filename'] ?? null;
        $sha256 = $artifact['sha256'] ?? null;
        if (! is_string($filename) || $filename === '' || ! is_string($sha256) || ! preg_match('/^[0-9a-f]{64}$/i', $sha256)) {
            throw new FastSearchException(sprintf(
                'Release manifest artifact entry for "%s" is missing a valid filename or sha256 checksum.',
                $platformKey,
            ));
        }

        $version = is_string($decoded['version'] ?? null) ? $decoded['version'] : 'unknown';

        return [
            'version' => $version,
            'protocol_version' => $protocolVersion,
            'filename' => $filename,
            'sha256' => strtolower($sha256),
        ];
    }

    /**
     * @return array{filename: string, sha256: string}
     */
    public function resolveFromChecksums(string $checksumsBody, string $platformKey): array
    {
        $filename = $this->artifactFilename($platformKey);

        try {
            $sha256 = $this->binaryVerifier->parseSha256Sums($checksumsBody, $filename);

            return ['filename' => $filename, 'sha256' => $sha256];
        } catch (FastSearchException) {
            $sha256 = $this->binaryVerifier->parseSha256Sums($checksumsBody, 'fastsearchd');

            return ['filename' => 'fastsearchd', 'sha256' => $sha256];
        }
    }
}
