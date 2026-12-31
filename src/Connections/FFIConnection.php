<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Connections;

use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use FFI;
use FFI\Exception;

/**
 * Minimal PHP FFI wrapper for the Blood C ABI shared library (engine/cabi.blood, FS-082/FS-083).
 *
 * Phase 1 default transport remains the local Unix-socket daemon (ADR-002).
 * This binding exposes stateless protocol/segment validation exports for embedded verification.
 */
final class FFIConnection
{
    private const C_DECLARATIONS = <<<'C'
        uint32_t fastsearch_protocol_version(void);
        uint32_t fastsearch_segment_format_version(void);
        int32_t fastsearch_validate_index_name(const uint8_t *bytes_ptr, size_t bytes_len);
        int32_t fastsearch_verify_segment(const uint8_t *bytes_ptr, size_t bytes_len);
        C;

    private FFI $ffi;

    public function __construct(string $libraryPath)
    {
        if (! extension_loaded('ffi')) {
            throw new EngineUnavailableException('PHP FFI extension is not loaded.');
        }

        if (! is_file($libraryPath) || ! is_readable($libraryPath)) {
            throw new EngineUnavailableException('FastSearch shared library does not exist or is not readable.');
        }

        try {
            /** @var FFI $ffi */
            $ffi = FFI::cdef(self::C_DECLARATIONS, $libraryPath);
            $this->ffi = $ffi;
        } catch (Exception $e) {
            throw new EngineUnavailableException('Failed to initialize FastSearch FFI library: '.$e->getMessage(), 0, $e);
        }
    }

    public function protocolVersion(): int
    {
        /** @phpstan-ignore method.notFound */
        return (int) $this->ffi->fastsearch_protocol_version();
    }

    public function segmentFormatVersion(): int
    {
        /** @phpstan-ignore method.notFound */
        return (int) $this->ffi->fastsearch_segment_format_version();
    }

    public function validateIndexName(string $name): bool
    {
        $len = strlen($name);
        if ($len === 0) {
            return false;
        }

        $buf = $this->copyToBuffer($name, $len);

        /** @phpstan-ignore method.notFound */
        return ((int) $this->ffi->fastsearch_validate_index_name($buf, $len)) === 1;
    }

    public function verifySegment(string $bytes): bool
    {
        $len = strlen($bytes);
        if ($len === 0) {
            return false;
        }

        $buf = $this->copyToBuffer($bytes, $len);

        /** @phpstan-ignore method.notFound */
        return ((int) $this->ffi->fastsearch_verify_segment($buf, $len)) === 1;
    }

    /**
     * @param  int<1, max>  $length
     */
    private function copyToBuffer(string $bytes, int $length): FFI\CData
    {
        $buf = $this->ffi->new("uint8_t[{$length}]");
        FFI::memcpy($buf, $bytes, $length);

        return $buf;
    }
}
