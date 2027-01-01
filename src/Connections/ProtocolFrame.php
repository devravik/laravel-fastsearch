<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Connections;

use DevRavik\FastSearch\Exceptions\ProtocolException;

/**
 * Binary frame codec matching docs/engine-protocol.md (v1).
 *
 * Frame layout: 16-byte little-endian header + UTF-8 JSON payload.
 * [0..3] Magic "FSCH", [4..5] version u16, [6..7] flags u16,
 * [8..11] payload_len u32, [12..15] request_id u32.
 */
final class ProtocolFrame
{
    public const MAGIC = 'FSCH';

    public const VERSION = 1;

    public const HEADER_BYTES = 16;

    public const MAX_FRAME_BYTES = 16777216;

    public const INDEX_NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    public static function validateIndexName(string $index): void
    {
        if (preg_match(self::INDEX_NAME_PATTERN, $index) !== 1) {
            throw new ProtocolException('Invalid FastSearch index name.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function encode(int $requestId, array $payload, int $maxFrameBytes = self::MAX_FRAME_BYTES): string
    {
        $limit = min(max(1, $maxFrameBytes), self::MAX_FRAME_BYTES);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($json)) {
            throw new ProtocolException('Failed to encode FastSearch request payload as JSON.');
        }

        $length = strlen($json);
        if ($length > $limit) {
            throw new ProtocolException('FastSearch request payload exceeds maximum frame size.');
        }

        $header = self::MAGIC.pack('vvVV', self::VERSION, 0, $length, $requestId & 0xFFFFFFFF);

        return $header.$json;
    }

    /**
     * @return array{version: int, flags: int, length: int, request_id: int}
     */
    public static function decodeHeader(string $header, int $maxFrameBytes = self::MAX_FRAME_BYTES): array
    {
        if (strlen($header) !== self::HEADER_BYTES) {
            throw new ProtocolException('Truncated FastSearch response header.');
        }

        if (substr($header, 0, 4) !== self::MAGIC) {
            throw new ProtocolException('Invalid FastSearch frame magic.');
        }

        $unpacked = unpack('vversion/vflags/Vlength/Vrequest_id', substr($header, 4));
        if (! is_array($unpacked)) {
            throw new ProtocolException('Failed to unpack FastSearch frame header.');
        }

        $version = (int) $unpacked['version'];
        if ($version !== self::VERSION) {
            throw new ProtocolException('Unsupported FastSearch protocol version.');
        }

        $limit = min(max(1, $maxFrameBytes), self::MAX_FRAME_BYTES);
        $length = (int) $unpacked['length'];
        if ($length < 1 || $length > $limit) {
            throw new ProtocolException('FastSearch frame payload length out of bounds.');
        }

        return [
            'version' => $version,
            'flags' => (int) $unpacked['flags'],
            'length' => $length,
            'request_id' => (int) $unpacked['request_id'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodePayload(string $json): array
    {
        $decoded = json_decode($json, true);
        if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new ProtocolException('Invalid JSON payload in FastSearch response.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public static function normalizeDocumentId(mixed $id): string
    {
        if (is_int($id)) {
            return (string) $id;
        }

        if (is_string($id)) {
            if ($id === '') {
                throw new \InvalidArgumentException('Document ID must be a non-empty string or integer; empty string given.');
            }

            return $id;
        }

        throw new \InvalidArgumentException(sprintf(
            'Document ID must be a non-empty string or integer; %s given.',
            get_debug_type($id),
        ));
    }
}
