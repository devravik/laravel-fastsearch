<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Support\BinaryVerifier;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Performs guided, idempotent FastSearch installation with checksum verification and binary preservation.
 */
final class EngineInstaller
{
    public function __construct(
        private readonly PlatformDetector $platformDetector = new PlatformDetector,
        private readonly RequirementChecker $requirementChecker = new RequirementChecker,
        private readonly StorageChecker $storageChecker = new StorageChecker,
        private readonly EngineReleaseResolver $releaseResolver = new EngineReleaseResolver,
        private readonly BinaryVerifier $binaryVerifier = new BinaryVerifier,
    ) {}

    /**
     * @param  array{
     *     binary?: string|null,
     *     url?: string|null,
     *     checksums_url?: string|null,
     *     sha256?: string|null,
     *     repository?: string|null,
     *     release_tag?: string|null,
     *     force?: bool,
     *     no_start?: bool,
     *     skip_platform_check?: bool,
     *     config_publish_path?: string|null,
     *     config_source_path?: string|null
     * }  $options
     * @return array{
     *     ok: bool,
     *     steps: array<int, RequirementResult>,
     *     binary_path: string,
     *     started: bool
     * }
     */
    public function install(FastSearchManager $manager, array $options = []): array
    {
        $config = $manager->getConfig();
        $lifecycle = $manager->lifecycle();
        $binaryDestination = $lifecycle->getBinaryPath();
        $platform = $this->platformDetector->detect();

        /** @var array<int, RequirementResult> $steps */
        $steps = [];

        $prereqs = $this->requirementChecker->checkPrerequisites($manager);
        foreach ($prereqs['checks'] as $check) {
            if (in_array($check->category, ['system', 'php', 'framework'], true)) {
                $steps[] = $check;
            }
        }

        if ($this->hasBlockingFailure($steps)) {
            return [
                'ok' => false,
                'steps' => $steps,
                'binary_path' => $binaryDestination,
                'started' => false,
            ];
        }

        $storageResults = $this->storageChecker->prepareDirectories($config);
        $steps = array_merge($steps, $storageResults);
        if ($this->hasBlockingFailure($storageResults)) {
            return [
                'ok' => false,
                'steps' => $steps,
                'binary_path' => $binaryDestination,
                'started' => false,
            ];
        }

        $steps[] = $this->publishConfig(
            $options['config_source_path'] ?? dirname(__DIR__, 2).'/config/fastsearch.php',
            $options['config_publish_path'] ?? config_path('fastsearch.php'),
            (bool) ($options['force'] ?? false),
        );

        $binaryReplaced = false;
        $binarySteps = $this->installBinary($lifecycle, $platform, $options, $binaryReplaced);
        $steps = array_merge($steps, $binarySteps);
        if ($this->hasBlockingFailure($binarySteps)) {
            return [
                'ok' => false,
                'steps' => $steps,
                'binary_path' => $binaryDestination,
                'started' => false,
            ];
        }

        $started = false;
        if ((bool) ($options['no_start'] ?? false)) {
            $steps[] = RequirementResult::pass(
                'engine',
                'daemon_start',
                'Engine daemon',
                'startup skipped (--no-start)',
            );
        } else {
            $startResult = $this->startAndVerify($lifecycle, $binaryReplaced);
            $steps[] = $startResult;
            $started = $startResult->isPass();
        }

        return [
            'ok' => ! $this->hasBlockingFailure($steps),
            'steps' => $steps,
            'binary_path' => $binaryDestination,
            'started' => $started,
        ];
    }

    /**
     * @param  array<string, mixed>  $platform
     * @param  array<string, mixed>  $options
     * @return array<int, RequirementResult>
     */
    private function installBinary(EngineLifecycle $lifecycle, array $platform, array $options, bool &$binaryReplaced = false): array
    {
        $dest = $lifecycle->getBinaryPath();
        $localBinary = is_string($options['binary'] ?? null) ? $options['binary'] : null;
        $url = is_string($options['url'] ?? null) ? $options['url'] : null;
        $checksumsUrl = is_string($options['checksums_url'] ?? null) ? $options['checksums_url'] : null;
        $expectedSha256 = is_string($options['sha256'] ?? null) && $options['sha256'] !== '' ? strtolower(trim($options['sha256'])) : null;
        $skipPlatformCheck = (bool) ($options['skip_platform_check'] ?? false);
        $force = (bool) ($options['force'] ?? false);

        if ($localBinary !== null && $localBinary !== '') {
            $steps = $this->installFromLocalFile($localBinary, $dest, $expectedSha256, $skipPlatformCheck);
            $binaryReplaced = ! $this->hasBlockingFailure($steps);

            return $steps;
        }

        if ($url !== null && $url !== '') {
            $steps = $this->installFromRemoteUrl($url, $checksumsUrl, $dest, $expectedSha256, $skipPlatformCheck);
            $binaryReplaced = ! $this->hasBlockingFailure($steps);

            return $steps;
        }

        $platformKey = is_string($platform['platform_key'] ?? null) ? $platform['platform_key'] : null;
        if ($platformKey === null) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    'Cannot resolve a prebuilt binary for an unsupported platform.',
                    'Use a Linux x86_64 or aarch64 host, or supply a verified local binary with --binary=... --sha256=....',
                ),
            ];
        }

        $releaseTag = is_string($options['release_tag'] ?? null) && $options['release_tag'] !== '' ? $options['release_tag'] : null;
        if (! $force && $releaseTag === null && $lifecycle->isBinaryInstalled()) {
            try {
                $this->binaryVerifier->verifyPlatformCompatibility($dest);

                return [
                    RequirementResult::pass(
                        'engine',
                        'binary_install',
                        'Native engine binary',
                        sprintf('already installed and verified (%s; pass --force or --release-tag to upgrade)', $dest),
                    ),
                ];
            } catch (Throwable) {
                // Existing binary is incompatible; proceed to download a valid one while keeping backup until verified.
            }
        }

        $repository = is_string($options['repository'] ?? null) ? $options['repository'] : null;
        $baseUrl = $this->releaseResolver->baseDownloadUrl($repository, $releaseTag);

        try {
            $resolved = $this->resolveRemoteArtifact($baseUrl, $platformKey);
        } catch (Throwable $e) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    sprintf('Failed to locate compatible engine release (%s): %s', $baseUrl, $e->getMessage()),
                    'Check network connectivity or install offline with php artisan fastsearch:install --binary=/path/to/fastsearchd --sha256=<hash>.',
                ),
            ];
        }

        $artifactUrl = $baseUrl.'/'.$resolved['filename'];

        $steps = $this->installFromRemoteUrl($artifactUrl, null, $dest, $resolved['sha256'], $skipPlatformCheck);
        $binaryReplaced = ! $this->hasBlockingFailure($steps);

        return $steps;
    }

    /**
     * @return array{filename: string, sha256: string}
     */
    private function resolveRemoteArtifact(string $baseUrl, string $platformKey): array
    {
        $manifestResponse = Http::timeout(15)->get($baseUrl.'/'.EngineReleaseResolver::MANIFEST_FILENAME);
        if ($manifestResponse->successful()) {
            $parsed = $this->releaseResolver->parseManifest($manifestResponse->body(), $platformKey);

            return ['filename' => $parsed['filename'], 'sha256' => $parsed['sha256']];
        }

        $sumsResponse = Http::timeout(15)->get($baseUrl.'/'.EngineReleaseResolver::CHECKSUMS_FILENAME);
        if ($sumsResponse->successful()) {
            return $this->releaseResolver->resolveFromChecksums($sumsResponse->body(), $platformKey);
        }

        throw new \RuntimeException(sprintf(
            'Neither %s (HTTP %d) nor %s (HTTP %d) was available.',
            EngineReleaseResolver::MANIFEST_FILENAME,
            $manifestResponse->status(),
            EngineReleaseResolver::CHECKSUMS_FILENAME,
            $sumsResponse->status(),
        ));
    }

    /**
     * @return array<int, RequirementResult>
     */
    private function installFromLocalFile(
        string $sourcePath,
        string $destPath,
        ?string $expectedSha256,
        bool $skipPlatformCheck,
    ): array {
        if (! is_file($sourcePath)) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    sprintf('Local binary file not found: %s', $sourcePath),
                    'Verify the --binary path and try again.',
                ),
            ];
        }

        $actualSha = hash_file('sha256', $sourcePath);
        if ($actualSha === false) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    sprintf('Unable to hash binary file: %s', $sourcePath),
                    'Verify file permissions on the source binary.',
                ),
            ];
        }

        $shaToVerify = $expectedSha256 ?? $actualSha;

        return $this->verifyAndInstallTempFile($sourcePath, $destPath, $shaToVerify, $skipPlatformCheck, false);
    }

    /**
     * @return array<int, RequirementResult>
     */
    private function installFromRemoteUrl(
        string $url,
        ?string $checksumsUrl,
        string $destPath,
        ?string $expectedSha256,
        bool $skipPlatformCheck,
    ): array {
        if (! str_starts_with(strtolower($url), 'https://')) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    sprintf('Refusing insecure non-HTTPS binary URL: %s', $url),
                    'Use an https:// URL or install locally with --binary=/path/to/fastsearchd.',
                ),
            ];
        }

        if ($checksumsUrl !== null && $checksumsUrl !== '' && ! str_starts_with(strtolower($checksumsUrl), 'https://')) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    sprintf('Refusing insecure non-HTTPS checksums URL: %s', $checksumsUrl),
                    'Use an https:// checksums URL or pass --sha256=<hex> directly.',
                ),
            ];
        }

        if ($expectedSha256 === null && ($checksumsUrl === null || $checksumsUrl === '')) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    'Refusing unverified download: supply --sha256=<hex> or --checksums-url=<url>.',
                    'Provide --sha256 or --checksums-url, or use --binary for local installation.',
                ),
            ];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'fastsearchd-');
        if ($tmpFile === false) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    'Failed to create temporary download file.',
                    'Ensure the system temporary directory is writable.',
                ),
            ];
        }

        try {
            if ($expectedSha256 === null) {
                $sumsResponse = Http::timeout(30)->get((string) $checksumsUrl);
                if (! $sumsResponse->successful()) {
                    return [
                        RequirementResult::fail(
                            'engine',
                            'binary_install',
                            'Native engine binary',
                            sprintf('Failed to download checksums from %s (HTTP %d).', (string) $checksumsUrl, $sumsResponse->status()),
                            'Verify the checksums URL or install offline with --binary and --sha256.',
                        ),
                    ];
                }

                $artifactName = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'fastsearchd';
                $expectedSha256 = $this->binaryVerifier->parseSha256Sums($sumsResponse->body(), $artifactName);
            }

            $response = Http::timeout(120)->sink($tmpFile)->get($url);
            if (! $response->successful()) {
                return [
                    RequirementResult::fail(
                        'engine',
                        'binary_install',
                        'Native engine binary',
                        sprintf('Failed to download binary from %s (HTTP %d).', $url, $response->status()),
                        'Verify network connectivity and URL, or install offline with --binary and --sha256.',
                    ),
                ];
            }

            if ((! is_file($tmpFile) || filesize($tmpFile) === 0) && $response->body() !== '') {
                file_put_contents($tmpFile, $response->body());
            }

            return $this->verifyAndInstallTempFile($tmpFile, $destPath, (string) $expectedSha256, $skipPlatformCheck, true);
        } catch (Throwable $e) {
            return [
                RequirementResult::fail(
                    'engine',
                    'binary_install',
                    'Native engine binary',
                    'Binary download or verification failed: '.$e->getMessage(),
                    'Existing binary (if any) was preserved. Check network/checksums or use --binary.',
                ),
            ];
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array<int, RequirementResult>
     */
    private function verifyAndInstallTempFile(
        string $sourcePath,
        string $destPath,
        string $expectedSha256,
        bool $skipPlatformCheck,
        bool $unlinkSourceOnFailure,
    ): array {
        $steps = [];

        try {
            $this->binaryVerifier->verify($sourcePath, $expectedSha256);
            $steps[] = RequirementResult::pass('engine', 'binary_checksum', 'SHA-256 checksum', 'verified');

            if (! $skipPlatformCheck) {
                $this->binaryVerifier->verifyPlatformCompatibility($sourcePath);
                $steps[] = RequirementResult::pass('engine', 'binary_arch', 'Binary architecture', 'ELF64 compatible');
            }

            $this->binaryVerifier->installVerified($sourcePath, $destPath, $expectedSha256);
            $steps[] = RequirementResult::pass('engine', 'binary_install', 'Native engine binary', sprintf('installed at %s', $destPath));

            return $steps;
        } catch (Throwable $e) {
            if ($unlinkSourceOnFailure) {
                @unlink($sourcePath);
            }

            $steps[] = RequirementResult::fail(
                'engine',
                'binary_install',
                'Native engine binary',
                $e->getMessage().' Any existing installed binary was preserved.',
                'Provide a verified binary matching your host OS and CPU architecture.',
            );

            return $steps;
        }
    }

    private function publishConfig(string $sourcePath, string $destPath, bool $force): RequirementResult
    {
        if (is_file($destPath) && ! $force) {
            return RequirementResult::pass(
                'configuration',
                'config_publish',
                'Configuration',
                sprintf('preserved existing %s (use --force to overwrite)', $destPath),
            );
        }

        if (! is_file($sourcePath)) {
            return RequirementResult::warn(
                'configuration',
                'config_publish',
                'Configuration',
                sprintf('Package config template not found at %s.', $sourcePath),
                'Run php artisan vendor:publish --tag=fastsearch-config manually.',
            );
        }

        $dir = dirname($destPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return RequirementResult::fail(
                'configuration',
                'config_publish',
                'Configuration',
                sprintf('Cannot create config directory: %s', $dir),
                sprintf('Ensure "%s" is writable.', $dir),
            );
        }

        if (! @copy($sourcePath, $destPath)) {
            return RequirementResult::fail(
                'configuration',
                'config_publish',
                'Configuration',
                sprintf('Failed to write config file: %s', $destPath),
                sprintf('Ensure "%s" is writable or run php artisan vendor:publish --tag=fastsearch-config.', $destPath),
            );
        }

        return RequirementResult::pass(
            'configuration',
            'config_publish',
            'Configuration',
            sprintf('published (%s)', $destPath),
        );
    }

    private function startAndVerify(EngineLifecycle $lifecycle, bool $restart = false): RequirementResult
    {
        try {
            if ($restart) {
                $lifecycle->restart();
            } else {
                $lifecycle->start();
            }

            $health = $lifecycle->health();
            $attempts = 0;
            while (! (bool) ($health['running'] ?? false) && $attempts < 20) {
                usleep(50_000);
                $health = $lifecycle->health();
                $attempts++;
            }

            $running = (bool) ($health['running'] ?? false);
            $protocol = $health['protocol_version'] ?? null;

            if (! $running) {
                return RequirementResult::fail(
                    'engine',
                    'daemon_start',
                    'Engine daemon',
                    'FastSearch daemon did not respond after startup.',
                    sprintf('Inspect daemon logs at %s and verify socket permissions.', $lifecycle->getLogFile()),
                );
            }

            if ($protocol !== ProtocolFrame::VERSION) {
                return RequirementResult::fail(
                    'engine',
                    'daemon_start',
                    'Engine daemon',
                    sprintf(
                        'Protocol mismatch after startup: daemon reported %s, expected %d.',
                        is_scalar($protocol) ? (string) $protocol : 'unknown',
                        ProtocolFrame::VERSION,
                    ),
                    'Reinstall a package-compatible fastsearchd binary and restart the daemon.',
                );
            }

            return RequirementResult::pass(
                'engine',
                'daemon_start',
                'Engine daemon',
                sprintf('running (protocol v%d)', $protocol),
            );
        } catch (Throwable $e) {
            return RequirementResult::fail(
                'engine',
                'daemon_start',
                'Engine daemon',
                'Failed to start FastSearch daemon: '.$e->getMessage(),
                sprintf('Check %s and run php artisan fastsearch:doctor.', $lifecycle->getLogFile()),
            );
        }
    }

    /**
     * @param  array<int, RequirementResult>  $results
     */
    private function hasBlockingFailure(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->isBlocking()) {
                return true;
            }
        }

        return false;
    }
}
