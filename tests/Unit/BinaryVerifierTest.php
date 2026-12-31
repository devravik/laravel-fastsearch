<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Support\BinaryVerifier;
use PHPUnit\Framework\TestCase;

final class BinaryVerifierTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/fastsearch-bin-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
        parent::tearDown();
    }

    public function test_verifies_and_atomically_installs_matching_binary(): void
    {
        $source = $this->tempDir.'/src-bin';
        $dest = $this->tempDir.'/fastsearchd';
        file_put_contents($source, "fake-binary-bytes\n");
        $digest = (string) hash_file('sha256', $source);

        $verifier = new BinaryVerifier;
        $verifier->installVerified($source, $dest, $digest);

        $this->assertFileExists($dest);
        $this->assertSame($digest, hash_file('sha256', $dest));
        $this->assertTrue(is_executable($dest));
    }

    public function test_rejects_mismatched_checksum_and_invalid_digest_format(): void
    {
        $source = $this->tempDir.'/src-bin';
        $dest = $this->tempDir.'/fastsearchd';
        file_put_contents($source, "fake-binary-bytes\n");

        $verifier = new BinaryVerifier;

        try {
            $verifier->installVerified($source, $dest, str_repeat('0', 64));
            $this->fail('Expected checksum verification failure.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('checksum', strtolower($e->getMessage()));
        }
        $this->assertFileDoesNotExist($dest);

        $this->expectException(FastSearchException::class);
        $this->expectExceptionMessage('64-character hex string');
        $verifier->verify($source, 'not-a-sha256');
    }
}
