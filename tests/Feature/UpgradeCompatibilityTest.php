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
        $this->assertSame(0, Artisan::call('fastsearch:install'));
        $this->assertSame(0, Artisan::call('fastsearch:install', ['--force' => true]));
    }
}
