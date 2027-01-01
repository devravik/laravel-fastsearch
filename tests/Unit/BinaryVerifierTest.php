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

    public function test_parses_sha256sums_manifest_and_rejects_missing_artifact(): void
    {
        $digest = str_repeat('a', 64);
        $manifest = "# Release checksums\n{$digest}  fastsearchd\n".str_repeat('b', 64)." *libfastsearch.so\n";

        $verifier = new BinaryVerifier;
        $this->assertSame($digest, $verifier->parseSha256Sums($manifest, 'fastsearchd'));
        $this->assertSame(str_repeat('b', 64), $verifier->parseSha256Sums($manifest, './libfastsearch.so'));

        $this->expectException(FastSearchException::class);
        $this->expectExceptionMessage('not found in SHA256SUMS manifest');
        $verifier->parseSha256Sums($manifest, 'missing-binary');
    }

    public function test_verifies_linux_elf_platform_compatibility_and_rejects_wrong_arch(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Linux ELF platform check only applies on Linux.');
        }

        $verifier = new BinaryVerifier;
        $hostArch = strtolower(php_uname('m'));
        $hostMachine = match ($hostArch) {
            'x86_64', 'amd64' => 0x3E,
            'aarch64', 'arm64' => 0xB7,
            default => 0x3E,
        };
        $wrongMachine = $hostMachine === 0x3E ? 0xB7 : 0x3E;

        $validElf = $this->tempDir.'/valid-elf';
        file_put_contents($validElf, "\x7fELF\x02\x01\x01".str_repeat("\x00", 11).pack('v', $hostMachine));
        $verifier->verifyPlatformCompatibility($validElf);
        $this->assertTrue(true);

        $wrongArchElf = $this->tempDir.'/wrong-arch-elf';
        file_put_contents($wrongArchElf, "\x7fELF\x02\x01\x01".str_repeat("\x00", 11).pack('v', $wrongMachine));

        $this->expectException(FastSearchException::class);
        $this->expectExceptionMessage('does not match host architecture');
        $verifier->verifyPlatformCompatibility($wrongArchElf);
    }
}
