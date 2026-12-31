<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use PHPUnit\Framework\TestCase;

final class NativeDaemonTest extends TestCase
{
    private string $tempDir = '';

    private string $socketPath = '';

    private string $indexPath = '';

    /** @var resource|null */
    private $proc = null;

    protected function setUp(): void
    {
        parent::setUp();

        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run native daemon integration tests.');
        }

        $this->tempDir = sys_get_temp_dir().'/fastsearch-native-'.bin2hex(random_bytes(6));
        $this->socketPath = $this->tempDir.'/engine.sock';
        $this->indexPath = $this->tempDir.'/indexes';
        mkdir($this->indexPath, 0700, true);

        $this->startDaemon($binary);
    }

    protected function tearDown(): void
    {
        $this->stopDaemon();

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_end_to_end_php_to_blood_unix_socket_and_mmap_restart_persistence(): void
    {
        $binary = (string) getenv('FASTSEARCH_BINARY');
        $conn = new SocketConnection($this->socketPath, 1000);
        $engine = new SocketEngine($conn);

        // 1. Ping & protocol version negotiation
        $this->assertTrue($engine->isAvailable());
        $ping = $engine->ping();
        $this->assertSame(1, $ping['protocol_version']);
        $this->assertSame('0.1.0', $ping['engine_version']);

        // 2. Check socket permissions are strictly 0600
        $perms = fileperms($this->socketPath);
        $this->assertIsInt($perms);
        $this->assertSame(0600, $perms & 0777);

        // 3. Batch index + commit (atomic write) + verify (mmap CRC32C)
        $indexed = $engine->indexBatch('products', [
            ['id' => '101', 'fields' => ['name' => 'Apple iPhone 16 Pro', 'description' => 'Titanium smartphone', 'sku' => 'APL-IP16']],
            ['id' => '102', 'fields' => ['name' => 'Samsung Galaxy S25', 'description' => 'Android phone', 'sku' => 'SAM-S25']],
            ['id' => '103', 'fields' => ['name' => 'Triphammer', 'description' => 'Microphone test', 'sku' => 'TRI-01']],
            ['id' => '104', 'fields' => ['name' => 'Café Latte Mug', 'description' => 'Ceramic cup', 'sku' => 'MUG-01']],
        ]);
        $this->assertSame(4, $indexed['indexed']);

        $commit = $engine->commit('products');
        $this->assertSame(1, $commit['generation']);

        $manifestPath = $this->indexPath.'/products.manifest.json';
        $this->assertFileExists($manifestPath);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertSame(1, $manifest['format_version']);
        $this->assertSame(1, $manifest['generation']);
        $this->assertSame(4, $manifest['active_document_count']);
        $this->assertSame('products.gen-1.fss', $manifest['segment_file']);
        $this->assertFileExists($this->indexPath.'/products.gen-1.fss');

        $verified = $engine->verify('products');
        $this->assertTrue($verified['valid']);
        $this->assertSame(4, $verified['doc_count']);

        // 4. Search modes + UTF-8 + trigram false-positive elimination + truncation + query limit
        try {
            $engine->search('products', str_repeat('a', 1100), 'contains', ['name'], 50);
            $this->fail('Expected exception for oversized query.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('PAYLOAD_TOO_LARGE', $e->getMessage());
        }

        $contains = $engine->search('products', 'iphone', 'contains', ['name', 'description', 'sku'], 50);
        $this->assertSame(['101'], $contains['ids']);
        $this->assertFalse($contains['truncated']);

        $short = $engine->search('products', '16', 'contains', ['name'], 50);
        $this->assertSame(['101'], $short['ids']);

        $prefix = $engine->search('products', 'sam gal', 'prefix', ['name'], 50);
        $this->assertSame(['102'], $prefix['ids']);

        $exact = $engine->search('products', 'SAM-S25', 'exact', ['sku'], 50);
        $this->assertSame(['102'], $exact['ids']);

        $tokens = $engine->search('products', 'pro apple', 'tokens', ['name'], 50);
        $this->assertSame(['101'], $tokens['ids']);

        $utf8 = $engine->search('products', 'café', 'contains', ['name'], 50);
        $this->assertSame(['104'], $utf8['ids']);

        // M07 autocomplete & typo-tolerant fuzzy search over Unix socket
        $suggestions = $engine->suggest('products', 'ip', 5);
        $this->assertSame(['ip16', 'iphone'], $suggestions);

        $fuzzy = $engine->fuzzy('products', 'iphoen', ['name'], 1, 10);
        $this->assertSame(['101'], $fuzzy['ids']);
        $this->assertFalse($fuzzy['truncated']);
        $this->assertNotEmpty($fuzzy['scores']);

        // Multi-client burst check: release idle keep-alive socket before concurrent forked clients
        // connect against sequential fastsearchd (backlog queuing verified).
        $conn->disconnect();
        if (function_exists('pcntl_fork')) {
            $pids = [];
            for ($c = 0; $c < 4; $c++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        $ce = new SocketEngine(new SocketConnection($this->socketPath, 2000));
                        $res = $ce->search('products', 'iphone', 'contains', ['name'], 10);
                        exit($res['ids'] === ['101'] ? 0 : 1);
                    } catch (\Throwable $e) {
                        exit(2);
                    }
                }
                if ($pid > 0) {
                    $pids[] = $pid;
                }
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
        }

        try {
            $engine->search('products', 'phone', 'contains', ['name', 'description'], 1);
            $this->fail('Expected CandidateLimitExceededException when matches exceed limit.');
        } catch (CandidateLimitExceededException $e) {
            $this->assertStringContainsString('limit', strtolower($e->getMessage()));
        }

        // 5. Delete + compact (publishes generation 2 and removes obsolete gen-1 segment)
        $del = $engine->deleteBatch('products', ['103']);
        $this->assertSame(1, $del['deleted']);
        $compact = $engine->compact('products');
        $this->assertTrue($compact['compacted']);
        $this->assertSame(3, $compact['active_docs']);
        $this->assertSame(2, $compact['generation']);
        $this->assertFileExists($this->indexPath.'/products.gen-2.fss');
        $this->assertFileDoesNotExist($this->indexPath.'/products.gen-1.fss');

        // 6. Restart daemon and confirm persistence via manifest.json + mmap_ro
        $this->sendShutdown();
        $this->stopDaemon();
        $this->startDaemon($binary);

        $reloaded = new SocketEngine(new SocketConnection($this->socketPath, 1000));
        $stats = $reloaded->stats('products');
        $this->assertSame(3, $stats['active_docs']);
        $this->assertSame(0, $stats['tombstones']);
        $this->assertSame(2, $stats['generation']);

        $afterRestart = $reloaded->search('products', 'iphone', 'contains', ['name'], 50);
        $this->assertSame(['101'], $afterRestart['ids']);

        // 7. Drop index removes manifest and active segment
        $dropped = $reloaded->dropIndex('products');
        $this->assertTrue($dropped['dropped']);
        $this->assertFileDoesNotExist($this->indexPath.'/products.manifest.json');
        $this->assertFileDoesNotExist($this->indexPath.'/products.gen-2.fss');

        $this->sendShutdown();
    }

    private function startDaemon(string $binary): void
    {
        if (file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tempDir.'/stdout.log', 'a'],
            2 => ['file', $this->tempDir.'/stderr.log', 'a'],
        ];

        $cmd = [$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->proc = $proc;

        $deadline = microtime(true) + 3.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath, 'fastsearchd did not publish Unix socket in time.');
    }

    private function sendShutdown(): void
    {
        try {
            $conn = new SocketConnection($this->socketPath, 500);
            $conn->send(['op' => 'shutdown', 'payload' => []]);
            $conn->disconnect();
        } catch (\Throwable $e) {
            // Daemon may close immediately on shutdown
        }
    }

    private function stopDaemon(): void
    {
        if (is_resource($this->proc)) {
            $deadline = microtime(true) + 1.5;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($this->proc);
                if (! $status['running']) {
                    break;
                }
                usleep(10000);
            }
            $status = proc_get_status($this->proc);
            if ($status['running']) {
                proc_terminate($this->proc, 15);
            }
            proc_close($this->proc);
        }
        $this->proc = null;
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
