<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Support\BinaryVerifier;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;

final class UpgradeCompatibilityTest extends TestCase
{
    public function test_binary_verifier_atomic_upgrade_and_rollback_preserves_working_binary_on_failure(): void
    {
        $tempDir = sys_get_temp_dir().'/fastsearch-upgrade-'.bin2hex(random_bytes(5));
        mkdir($tempDir, 0700, true);
        $dest = $tempDir.'/fastsearchd';
        $v1 = $tempDir.'/fastsearchd-v1';
        $badV2 = $tempDir.'/fastsearchd-v2-corrupt';

        file_put_contents($v1, "v1-binary-content\n");
        file_put_contents($badV2, "corrupt-v2-content\n");

        $v1Digest = (string) hash_file('sha256', $v1);
        $verifier = new BinaryVerifier;

        // Install v1
        $verifier->installVerified($v1, $dest, $v1Digest);
        $this->assertSame($v1Digest, hash_file('sha256', $dest));

        // Attempt upgrade to v2 with mismatched checksum: existing v1 binary must stay intact
        try {
            $verifier->installVerified($badV2, $dest, str_repeat('f', 64));
            $this->fail('Expected checksum failure during upgrade.');
        } catch (FastSearchException) {
        }

        $this->assertSame($v1Digest, hash_file('sha256', $dest));

        @unlink($v1);
        @unlink($badV2);
        @unlink($dest);
        @rmdir($tempDir);
    }

    public function test_install_command_runs_idempotently_across_reinstalls(): void
    {
        $tempDir = sys_get_temp_dir().'/fastsearch-idempotent-'.bin2hex(random_bytes(5));
        mkdir($tempDir, 0700, true);

        $hostArch = strtolower(php_uname('m'));
        $hostMachine = match ($hostArch) {
            'aarch64', 'arm64' => 0xB7,
            default => 0x3E,
        };
        $sourceBinary = $tempDir.'/fastsearchd-src';
        file_put_contents(
            $sourceBinary,
            "\x7fELF\x02\x01\x01".str_repeat("\x00", 9).pack('vv', 2, $hostMachine).str_repeat("\x00", 44).'payload',
        );
        $digest = (string) hash_file('sha256', $sourceBinary);

        config()->set('fastsearch.binary', $tempDir.'/engine/fastsearchd');
        config()->set('fastsearch.socket', $tempDir.'/sockets/engine.sock');
        config()->set('fastsearch.index_path', $tempDir.'/indexes');

        $params = [
            '--binary' => $sourceBinary,
            '--sha256' => $digest,
            '--no-start' => true,
        ];

        $this->assertSame(0, Artisan::call('fastsearch:install', $params));
        $this->assertSame(0, Artisan::call('fastsearch:install', $params + ['--force' => true]));

        @unlink($tempDir.'/engine/fastsearchd');
        @unlink($sourceBinary);
        @rmdir($tempDir.'/engine');
        @rmdir($tempDir.'/sockets');
        @rmdir($tempDir.'/indexes');
        @rmdir($tempDir.'/logs');
        @rmdir($tempDir);
    }
}
