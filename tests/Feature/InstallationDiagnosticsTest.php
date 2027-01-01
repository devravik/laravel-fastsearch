<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Installation\EngineInstaller;
use DevRavik\FastSearch\Installation\EngineReleaseResolver;
use DevRavik\FastSearch\Installation\ExtensionChecker;
use DevRavik\FastSearch\Installation\PlatformDetector;
use DevRavik\FastSearch\Installation\RequirementChecker;
use DevRavik\FastSearch\Installation\RequirementResult;
use DevRavik\FastSearch\Installation\StorageChecker;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Support\Facades\Http;

final class InstallationDiagnosticsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/fastsearch-install-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_platform_detector_handles_supported_and_unsupported_platforms(): void
    {
        $detector = new PlatformDetector;

        $x86 = $detector->check('Linux', 'amd64', null);
        $this->assertTrue($x86->isPass());
        $this->assertSame('linux-x86_64', $x86->metadata['platform_key']);

        $arm = $detector->check('Linux', 'arm64', null);
        $this->assertTrue($arm->isPass());
        $this->assertSame('linux-aarch64', $arm->metadata['platform_key']);

        $mac = $detector->check('Darwin', 'arm64', null);
        $this->assertTrue($mac->isFail());
        $this->assertTrue($mac->isBlocking());

        $badArch = $detector->check('Linux', 'riscv64', null);
        $this->assertTrue($badArch->isFail());
        $this->assertStringContainsString('riscv64', $badArch->summary);

        $this->assertStringContainsString('apt-get install', $detector->remediationForExtension('mbstring', 'debian', '8.3'));
        $this->assertStringContainsString('dnf install', $detector->remediationForExtension('mbstring', 'rhel', '8.3'));
        $this->assertStringContainsString('apk add', $detector->remediationForExtension('mbstring', 'alpine', '8.3'));
    }

    public function test_extension_checker_distinguishes_blocking_failures_warnings_and_optional_features(): void
    {
        $checker = new ExtensionChecker;

        $results = $checker->check([
            'php_version' => '8.1.29',
            'extensions' => ['mbstring' => false, 'ffi' => false],
            'functions' => ['stream_socket_client' => true, 'exec' => false, 'posix_kill' => false],
            'transports' => ['tcp'],
            'scout_available' => false,
        ]);

        $byKey = [];
        foreach ($results as $result) {
            $byKey[$result->key] = $result;
        }

        $this->assertTrue($byKey['php_version']->isFail());
        $this->assertTrue($byKey['ext_mbstring']->isFail());
        $this->assertTrue($byKey['unix_sockets']->isFail());
        $this->assertTrue($byKey['func_exec']->isWarn());
        $this->assertTrue($byKey['ext_posix']->isWarn());
        $this->assertTrue($byKey['ext_ffi']->isPass());
        $this->assertTrue($byKey['laravel_scout']->isPass());
    }

    public function test_storage_checker_validates_socket_path_length_and_permissions(): void
    {
        $checker = new StorageChecker;

        $longSocket = $this->tempDir.'/'.str_repeat('a', 120).'.sock';
        $results = $checker->prepareDirectories([
            'binary' => $this->tempDir.'/engine/fastsearchd',
            'index_path' => $this->tempDir.'/indexes',
            'socket' => $longSocket,
        ]);

        $socketCheck = array_values(array_filter($results, static fn (RequirementResult $r): bool => $r->key === 'socket_path'))[0];
        $this->assertTrue($socketCheck->isFail());
        $this->assertStringContainsString('bytes', $socketCheck->summary);

        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $roDir = $this->tempDir.'/readonly';
            mkdir($roDir, 0555, true);
            $roResults = $checker->prepareDirectories([
                'binary' => $roDir.'/engine/fastsearchd',
                'index_path' => $roDir.'/indexes',
                'socket' => $this->tempDir.'/sockets/engine.sock',
            ]);
            chmod($roDir, 0755);

            $engineCheck = array_values(array_filter($roResults, static fn (RequirementResult $r): bool => $r->key === 'dir_engine'))[0];
            $this->assertTrue($engineCheck->isFail());
        }
    }

    public function test_engine_release_resolver_parses_manifest_and_detects_protocol_mismatch(): void
    {
        $resolver = new EngineReleaseResolver;

        $this->assertSame('v0.1.0-beta.1', $resolver->resolveReleaseTag('0.1.0-beta.1'));
        $this->assertSame('latest', $resolver->resolveReleaseTag('dev-main'));
        $this->assertSame(
            'https://github.com/devravik/laravel-fastsearch/releases/download/v0.1.0-beta.1',
            $resolver->baseDownloadUrl(null, 'v0.1.0-beta.1'),
        );

        $sha = str_repeat('a', 64);
        $manifest = json_encode([
            'version' => '0.1.0-beta.1',
            'protocol_version' => ProtocolFrame::VERSION,
            'artifacts' => [
                'linux-x86_64' => [
                    'filename' => 'fastsearchd-linux-x86_64',
                    'sha256' => $sha,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $parsed = $resolver->parseManifest($manifest, 'linux-x86_64');
        $this->assertSame('fastsearchd-linux-x86_64', $parsed['filename']);
        $this->assertSame($sha, $parsed['sha256']);

        $badManifest = json_encode([
            'version' => '9.9.9',
            'protocol_version' => ProtocolFrame::VERSION + 99,
            'artifacts' => [],
        ], JSON_THROW_ON_ERROR);

        $this->expectException(FastSearchException::class);
        $this->expectExceptionMessage('protocol_version');
        $resolver->parseManifest($badManifest, 'linux-x86_64');
    }

    public function test_doctor_command_returns_failure_and_valid_json_when_binary_and_daemon_are_missing(): void
    {
        config()->set('fastsearch.binary', $this->tempDir.'/engine/fastsearchd');
        config()->set('fastsearch.socket', $this->tempDir.'/sockets/engine.sock');
        config()->set('fastsearch.index_path', $this->tempDir.'/indexes');

        $this->artisan('fastsearch:doctor', ['--json' => true])
            ->assertExitCode(1);

        /** @var FastSearchManager $manager */
        $manager = $this->app->make(FastSearchManager::class);
        $report = (new RequirementChecker)->run($manager, true);

        $this->assertSame(RequirementResult::STATUS_FAIL, $report['status']);
        $this->assertGreaterThan(0, $report['blocking_failures']);
    }

    public function test_install_check_is_read_only_and_succeeds_without_creating_directories(): void
    {
        config()->set('fastsearch.binary', $this->tempDir.'/check-only/engine/fastsearchd');
        config()->set('fastsearch.socket', $this->tempDir.'/check-only/sockets/engine.sock');
        config()->set('fastsearch.index_path', $this->tempDir.'/check-only/indexes');

        $this->artisan('fastsearch:install', ['--check' => true])
            ->expectsOutputToContain('Prerequisite check passed.')
            ->assertExitCode(0);

        $this->assertDirectoryDoesNotExist($this->tempDir.'/check-only/indexes');
    }

    public function test_offline_install_rejects_bad_checksum_and_wrong_arch_while_preserving_existing_binary(): void
    {
        $destBinary = $this->tempDir.'/engine/fastsearchd';
        mkdir(dirname($destBinary), 0755, true);
        $originalBytes = $this->makeElf64Binary(0x3E).'existing-good';
        file_put_contents($destBinary, $originalBytes);
        chmod($destBinary, 0755);

        $newGoodBinary = $this->tempDir.'/candidate-x86_64';
        file_put_contents($newGoodBinary, $this->makeElf64Binary(0x3E).'new-version');
        $newSha = hash_file('sha256', $newGoodBinary);
        $this->assertIsString($newSha);

        config()->set('fastsearch.binary', $destBinary);
        config()->set('fastsearch.socket', $this->tempDir.'/sockets/engine.sock');
        config()->set('fastsearch.index_path', $this->tempDir.'/indexes');

        $configDest = $this->tempDir.'/published-fastsearch.php';

        /** @var FastSearchManager $manager */
        $manager = $this->app->make(FastSearchManager::class);
        $installer = new EngineInstaller;

        // 1. Invalid SHA-256 preserves existing binary
        $badChecksum = $installer->install($manager, [
            'binary' => $newGoodBinary,
            'sha256' => str_repeat('0', 64),
            'no_start' => true,
            'config_publish_path' => $configDest,
        ]);
        $this->assertFalse($badChecksum['ok']);
        $this->assertSame($originalBytes, file_get_contents($destBinary));

        // 2. Wrong architecture preserves existing binary
        $wrongArchBinary = $this->tempDir.'/candidate-wrong-arch';
        $wrongMachine = php_uname('m') === 'aarch64' ? 0x3E : 0xB7;
        file_put_contents($wrongArchBinary, $this->makeElf64Binary($wrongMachine).'wrong-arch');
        $wrongArchResult = $installer->install($manager, [
            'binary' => $wrongArchBinary,
            'sha256' => hash_file('sha256', $wrongArchBinary) ?: '',
            'no_start' => true,
            'config_publish_path' => $configDest,
        ]);
        $this->assertFalse($wrongArchResult['ok']);
        $this->assertSame($originalBytes, file_get_contents($destBinary));

        // 3. Valid offline install succeeds and preserves existing user config on repeat run
        file_put_contents($configDest, "<?php return ['custom' => true];\n");
        $hostMachine = php_uname('m') === 'aarch64' ? 0xB7 : 0x3E;
        $hostBinary = $this->tempDir.'/candidate-host';
        $hostBytes = $this->makeElf64Binary($hostMachine).'host-v2';
        file_put_contents($hostBinary, $hostBytes);
        $hostSha = hash_file('sha256', $hostBinary) ?: '';

        $okFirst = $installer->install($manager, [
            'binary' => $hostBinary,
            'sha256' => $hostSha,
            'no_start' => true,
            'config_publish_path' => $configDest,
        ]);
        $this->assertTrue($okFirst['ok']);
        $this->assertSame($hostBytes, file_get_contents($destBinary));
        $this->assertStringContainsString("'custom' => true", (string) file_get_contents($configDest));

        // 4. Repeat run is idempotent
        $okSecond = $installer->install($manager, [
            'binary' => $hostBinary,
            'sha256' => $hostSha,
            'no_start' => true,
            'config_publish_path' => $configDest,
        ]);
        $this->assertTrue($okSecond['ok']);
        $this->assertSame($hostBytes, file_get_contents($destBinary));
    }

    public function test_install_fails_gracefully_when_network_is_unavailable(): void
    {
        Http::fake([
            '*' => Http::response('Not Found', 404),
        ]);

        config()->set('fastsearch.binary', $this->tempDir.'/netfail/engine/fastsearchd');
        config()->set('fastsearch.socket', $this->tempDir.'/netfail/sockets/engine.sock');
        config()->set('fastsearch.index_path', $this->tempDir.'/netfail/indexes');

        $this->artisan('fastsearch:install', ['--no-start' => true])
            ->expectsOutputToContain('Installation cannot continue.')
            ->assertExitCode(1);
    }

    private function makeElf64Binary(int $eMachine): string
    {
        return "\x7fELF"
            ."\x02" // EI_CLASS = ELFCLASS64
            ."\x01" // EI_DATA = ELFDATA2LSB
            ."\x01" // EI_VERSION
            .str_repeat("\x00", 9)
            .pack('vv', 2, $eMachine)
            .str_repeat("\x00", 44);
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
