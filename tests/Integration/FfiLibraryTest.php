<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\FFIConnection;
use PHPUnit\Framework\TestCase;

final class FfiLibraryTest extends TestCase
{
    public function test_loads_blood_cdylib_and_calls_c_abi_exports(): void
    {
        $library = getenv('FASTSEARCH_LIBRARY');
        if (! is_string($library) || $library === '' || ! is_file($library)) {
            $this->markTestSkipped('Set FASTSEARCH_LIBRARY to a built libfastsearch.so to run FFI integration tests.');
        }

        if (! extension_loaded('ffi') || ! in_array((string) ini_get('ffi.enable'), ['1', 'true', 'On'], true)) {
            $this->markTestSkipped('Run PHP with -d ffi.enable=1 to execute FFI integration tests.');
        }

        $conn = new FFIConnection($library);

        $this->assertSame(1, $conn->protocolVersion());
        $this->assertSame(1, $conn->segmentFormatVersion());
        $this->assertTrue($conn->validateIndexName('products'));
        $this->assertTrue($conn->validateIndexName('order_items-2027'));
        $this->assertFalse($conn->validateIndexName('../escape'));
        $this->assertFalse($conn->validateIndexName('Products'));
        $this->assertFalse($conn->validateIndexName(''));
        $this->assertFalse($conn->verifySegment('not-a-valid-fss1-segment'));
    }
}
