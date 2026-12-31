<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use DevRavik\FastSearch\Exceptions\ProtocolException;
use PHPUnit\Framework\TestCase;

final class SocketEngineTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/fastsearch-sock-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir.'/*') ?: [];
            foreach ($files as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_missing_socket_reports_unavailable(): void
    {
        $socketPath = $this->tempDir.'/missing.sock';
        $engine = new SocketEngine(new SocketConnection($socketPath, 50));

        $this->assertFalse($engine->isAvailable());

        $this->expectException(EngineUnavailableException::class);
        $engine->ping();
    }

    public function test_stale_socket_cleanup_and_lifecycle_health(): void
    {
        $socketPath = $this->tempDir.'/engine.sock';
        file_put_contents($socketPath, '');
        $lifecycle = new EngineLifecycle(
            $this->tempDir.'/missing-binary',
            $socketPath,
            $this->tempDir.'/indexes'
        );

        $health = $lifecycle->health();
        $this->assertFalse($health['running']);
        $this->assertFalse($health['binary_installed']);
        $this->assertTrue($lifecycle->removeStaleSocket());
        $this->assertFileDoesNotExist($socketPath);
        $this->assertFalse($lifecycle->removeStaleSocket());
    }

    public function test_unix_socket_round_trip_search_and_error_handling(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl extension is required for in-process mock daemon tests.');
        }

        $socketPath = $this->tempDir.'/mock.sock';
        $pid = pcntl_fork();

        if ($pid === -1) {
            $this->fail('Failed to fork mock daemon process.');
        }

        if ($pid === 0) {
            $this->runMockDaemon($socketPath, 5);
            exit(0);
        }

        try {
            $this->waitForSocket($socketPath);
            $engine = new SocketEngine(new SocketConnection($socketPath, 500));

            $this->assertTrue($engine->isAvailable());

            $search = $engine->search('products', 'iphone', 'contains', ['name'], 50);
            $this->assertSame(['101', '205'], $search['ids']);
            $this->assertSame(2, $search['total_candidates']);
            $this->assertFalse($search['truncated']);

            try {
                $engine->search('products', 'too-broad', 'contains', ['name'], 1);
                $this->fail('Expected CandidateLimitExceededException for truncated response.');
            } catch (CandidateLimitExceededException $e) {
                $this->assertStringContainsString('limit', strtolower($e->getMessage()));
            }

            try {
                $engine->verify('bad_version_trigger');
                $this->fail('Expected ProtocolException for mismatched protocol version.');
            } catch (ProtocolException $e) {
                $this->assertStringContainsString('protocol version', strtolower($e->getMessage()));
            }

            $stats = $engine->stats('products');
            $this->assertSame(2, $stats['active_docs']);
        } finally {
            pcntl_waitpid($pid, $status);
        }
    }

    private function waitForSocket(string $path): void
    {
        $deadline = microtime(true) + 2.0;
        while (! file_exists($path) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($path);
    }

    private function runMockDaemon(string $socketPath, int $maxRequests): void
    {
        $server = @stream_socket_server('unix://'.$socketPath, $errno, $errstr);
        if (! is_resource($server)) {
            exit(1);
        }
        @chmod($socketPath, 0600);

        $handled = 0;
        while ($handled < $maxRequests) {
            $client = @stream_socket_accept($server, 2);
            if (! is_resource($client)) {
                break;
            }
            stream_set_timeout($client, 2, 0);

            while ($handled < $maxRequests) {
                $hdrBytes = $this->readExactFromClient($client, ProtocolFrame::HEADER_BYTES);
                if ($hdrBytes === '') {
                    break;
                }
                $hdr = ProtocolFrame::decodeHeader($hdrBytes);
                $reqJson = $this->readExactFromClient($client, $hdr['length']);
                $req = ProtocolFrame::decodePayload($reqJson);
                $handled++;

                $response = $this->buildMockResponse($req);
                $frame = ProtocolFrame::encode($hdr['request_id'], $response);

                // Write in two chunks to exercise partial-read looping in PHP client
                $split = (int) floor(strlen($frame) / 2);
                fwrite($client, substr($frame, 0, $split));
                usleep(1000);
                fwrite($client, substr($frame, $split));
            }

            fclose($client);
        }

        fclose($server);
        @unlink($socketPath);
    }

    /**
     * @param  resource  $client
     */
    private function readExactFromClient($client, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = @fread($client, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return '';
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    /**
     * @param  array<string, mixed>  $req
     * @return array<string, mixed>
     */
    private function buildMockResponse(array $req): array
    {
        $op = $req['op'] ?? '';
        $index = $req['index'] ?? '';
        $payload = is_array($req['payload'] ?? null) ? $req['payload'] : [];

        if ($op === 'ping') {
            return [
                'status' => 'ok',
                'code' => 'OK',
                'protocol_version' => 1,
                'engine_version' => '0.1.0',
                'data' => [],
            ];
        }

        if ($op === 'search' && ($payload['query'] ?? '') === 'too-broad') {
            return [
                'status' => 'ok',
                'code' => 'OK',
                'protocol_version' => 1,
                'engine_version' => '0.1.0',
                'data' => [
                    'ids' => [],
                    'total_candidates' => 5001,
                    'truncated' => true,
                ],
            ];
        }

        if ($op === 'search') {
            return [
                'status' => 'ok',
                'code' => 'OK',
                'protocol_version' => 1,
                'engine_version' => '0.1.0',
                'data' => [
                    'ids' => ['101', '205'],
                    'total_candidates' => 2,
                    'truncated' => false,
                    'generation' => 3,
                    'latency_us' => 150,
                ],
            ];
        }

        if ($op === 'verify' && $index === 'bad_version_trigger') {
            return [
                'status' => 'ok',
                'code' => 'OK',
                'protocol_version' => 99,
                'engine_version' => '9.0.0',
                'data' => [],
            ];
        }

        return [
            'status' => 'ok',
            'code' => 'OK',
            'protocol_version' => 1,
            'engine_version' => '0.1.0',
            'data' => ['active_docs' => 2],
        ];
    }
}
