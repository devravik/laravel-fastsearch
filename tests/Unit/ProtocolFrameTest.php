<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Exceptions\ProtocolException;
use PHPUnit\Framework\TestCase;

final class ProtocolFrameTest extends TestCase
{
    public function test_encode_and_decode_round_trip(): void
    {
        $payload = ['op' => 'ping', 'payload' => []];
        $frame = ProtocolFrame::encode(42, $payload);

        $header = ProtocolFrame::decodeHeader(substr($frame, 0, ProtocolFrame::HEADER_BYTES));
        $body = ProtocolFrame::decodePayload(substr($frame, ProtocolFrame::HEADER_BYTES));

        $this->assertSame(ProtocolFrame::VERSION, $header['version']);
        $this->assertSame(0, $header['flags']);
        $this->assertSame(42, $header['request_id']);
        $this->assertSame(strlen($frame) - ProtocolFrame::HEADER_BYTES, $header['length']);
        $this->assertSame($payload, $body);
    }

    public function test_validates_index_names(): void
    {
        ProtocolFrame::validateIndexName('products');
        ProtocolFrame::validateIndexName('order_items-2026');
        ProtocolFrame::validateIndexName('a');

        foreach (['', 'Products', '../escape', '-bad', '_bad', str_repeat('a', 65), 'foo bar'] as $invalid) {
            try {
                ProtocolFrame::validateIndexName($invalid);
                $this->fail('Expected ProtocolException for index name: '.$invalid);
            } catch (ProtocolException $e) {
                $this->assertSame('Invalid FastSearch index name.', $e->getMessage());
            }
        }
    }

    public function test_rejects_bad_magic(): void
    {
        $header = 'NOPE'.pack('vvVV', 1, 0, 10, 1);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Invalid FastSearch frame magic.');
        ProtocolFrame::decodeHeader($header);
    }

    public function test_rejects_unsupported_version(): void
    {
        $header = ProtocolFrame::MAGIC.pack('vvVV', 99, 0, 10, 1);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Unsupported FastSearch protocol version.');
        ProtocolFrame::decodeHeader($header);
    }

    public function test_rejects_oversized_frame_length(): void
    {
        $header = ProtocolFrame::MAGIC.pack('vvVV', 1, 0, 20000000, 1);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('out of bounds');
        ProtocolFrame::decodeHeader($header);
    }

    public function test_rejects_truncated_header(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Truncated');
        ProtocolFrame::decodeHeader('FSCH');
    }

    public function test_rejects_invalid_json_payload(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('Invalid JSON');
        ProtocolFrame::decodePayload('{broken');
    }

    public function test_rejects_oversized_encode_payload(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('maximum frame size');
        ProtocolFrame::encode(1, ['op' => 'search', 'data' => str_repeat('a', 100)], 50);
    }
}
