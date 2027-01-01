<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentIdNormalizationTest extends TestCase
{
    public function test_normalizes_valid_document_ids_and_preserves_formats(): void
    {
        $this->assertSame('123', ProtocolFrame::normalizeDocumentId(123));
        $this->assertSame('0', ProtocolFrame::normalizeDocumentId(0));
        $this->assertSame('123', ProtocolFrame::normalizeDocumentId('123'));
        $this->assertSame('00123', ProtocolFrame::normalizeDocumentId('00123'));
        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', ProtocolFrame::normalizeDocumentId('550e8400-e29b-41d4-a716-446655440000'));
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', ProtocolFrame::normalizeDocumentId('01ARZ3NDEKTSV4RRFFQ69G5FAV'));
    }

    #[DataProvider('invalidIdProvider')]
    public function test_rejects_invalid_document_ids(mixed $invalidId): void
    {
        $this->expectException(InvalidArgumentException::class);
        ProtocolFrame::normalizeDocumentId($invalidId);
    }

    public function test_socket_engine_index_batch_rejects_invalid_id_before_ipc(): void
    {
        $engine = new SocketEngine(new SocketConnection('/nonexistent/fastsearch.sock', 50));

        $this->expectException(InvalidArgumentException::class);
        $engine->indexBatch('products', [
            ['id' => '', 'fields' => ['name' => 'Widget']],
        ]);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidIdProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'float' => [12.34],
            'bool true' => [true],
            'array' => [['123']],
            'object' => [new \stdClass],
        ];
    }
}
