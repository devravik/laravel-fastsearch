<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Console;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Support\BinaryVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'fastsearch:install
        {--binary= : Path to a local fastsearchd binary to verify and install}
        {--url= : HTTPS URL to a remote fastsearchd binary to download, verify, and install}
        {--checksums-url= : HTTPS URL to a SHA256SUMS.txt manifest for --url}
        {--sha256= : Expected 64-char SHA-256 hex digest for --binary or --url}
        {--skip-platform-check : Skip ELF architecture compatibility check}
        {--force : Overwrite published config file}';

    /** @var string */
    protected $description = 'Prepare FastSearch storage, optionally install a checksum-verified local or remote binary, and check health';

    public function handle(FastSearchManager $manager, BinaryVerifier $verifier): int
    {
        $lifecycle = $manager->lifecycle();
        $this->line(sprintf('Platform: %s (%s)', PHP_OS_FAMILY, php_uname('m')));

        $lifecycle->ensureDirectories();
        $this->info('Prepared FastSearch storage directories (mode 0700).');

        $sourceBinary = $this->option('binary');
        $remoteUrl = $this->option('url');
        $checksumsUrl = $this->option('checksums-url');
        $sha256 = $this->option('sha256');
        $skipPlatformCheck = (bool) $this->option('skip-platform-check');

        if (is_string($sourceBinary) && $sourceBinary !== '' && is_string($remoteUrl) && $remoteUrl !== '') {
            $this->error('Specify either --binary or --url, not both.');

            return self::FAILURE;
        }

        if (is_string($remoteUrl) && $remoteUrl !== '') {
            return $this->installFromRemoteUrl(
                $remoteUrl,
                is_string($checksumsUrl) ? $checksumsUrl : null,
                is_string($sha256) ? $sha256 : null,
                $skipPlatformCheck,
                $lifecycle->getBinaryPath(),
                $verifier
            ) ? $this->finishInstall($lifecycle->health()) : self::FAILURE;
        }

        if (is_string($sourceBinary) && $sourceBinary !== '') {
            if (! is_string($sha256) || trim($sha256) === '') {
                $this->error('Refusing to install binary without --sha256 checksum.');

                return self::FAILURE;
            }

            try {
                if (! $skipPlatformCheck) {
                    $verifier->verifyPlatformCompatibility($sourceBinary);
                }
                $verifier->installVerified($sourceBinary, $lifecycle->getBinaryPath(), $sha256);
                $this->info('Verified SHA-256 and installed fastsearchd.');
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        return $this->finishInstall($lifecycle->health());
    }

    private function installFromRemoteUrl(
        string $remoteUrl,
        ?string $checksumsUrl,
        ?string $sha256,
        bool $skipPlatformCheck,
        string $destinationPath,
        BinaryVerifier $verifier
    ): bool {
        if (! str_starts_with(strtolower(trim($remoteUrl)), 'https://')) {
            $this->error('Remote binary downloads require an https:// URL.');

            return false;
        }

        $expectedDigest = is_string($sha256) && trim($sha256) !== '' ? trim($sha256) : null;

        if ($expectedDigest === null) {
            if ($checksumsUrl === null || trim($checksumsUrl) === '') {
                $this->error('Refusing remote install without --sha256 or --checksums-url.');

                return false;
            }

            if (! str_starts_with(strtolower(trim($checksumsUrl)), 'https://')) {
                $this->error('Remote checksum manifest requires an https:// URL.');

                return false;
            }

            $manifestResponse = Http::timeout(30)->get($checksumsUrl);
            if (! $manifestResponse->successful()) {
                $this->error(sprintf('Failed to download SHA256SUMS manifest (HTTP %d).', $manifestResponse->status()));

                return false;
            }

            $artifactName = basename((string) parse_url($remoteUrl, PHP_URL_PATH));
            try {
                $expectedDigest = $verifier->parseSha256Sums($manifestResponse->body(), $artifactName);
            } catch (FastSearchException $e) {
                $this->error($e->getMessage());

                return false;
            }
        }

        $destDir = dirname($destinationPath);
        if (! is_dir($destDir) && ! @mkdir($destDir, 0700, true) && ! is_dir($destDir)) {
            $this->error('Unable to create native engine installation directory.');

            return false;
        }

        $tmpDownload = $destinationPath.'.download.'.bin2hex(random_bytes(6));

        try {
            $response = Http::timeout(60)->get($remoteUrl);
            if (! $response->successful()) {
                $this->error(sprintf('Failed to download native binary (HTTP %d).', $response->status()));

                return false;
            }

            if (@file_put_contents($tmpDownload, $response->body()) === false) {
                $this->error('Failed to write downloaded binary to temporary path.');

                return false;
            }

            if (! $skipPlatformCheck) {
                $verifier->verifyPlatformCompatibility($tmpDownload);
            }

            $verifier->installVerified($tmpDownload, $destinationPath, $expectedDigest);
            $this->info('Downloaded, verified SHA-256, and installed fastsearchd.');

            return true;
        } catch (FastSearchException $e) {
            $this->error($e->getMessage());

            return false;
        } finally {
            if (is_file($tmpDownload)) {
                @unlink($tmpDownload);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $health
     */
    private function finishInstall(array $health): int
    {
        $this->callSilent('vendor:publish', [
            '--tag' => 'fastsearch-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $this->line('Binary installed: '.(($health['binary_installed'] ?? false) ? 'yes' : 'no'));
        $this->line('Daemon running:   '.(($health['running'] ?? false) ? 'yes' : 'no'));
        $this->line('Next: add DevRavik\\FastSearch\\Concerns\\FastSearchable to your models, register them in config/fastsearch.php, and run php artisan fastsearch:index --all.');

        return self::SUCCESS;
    }
}
