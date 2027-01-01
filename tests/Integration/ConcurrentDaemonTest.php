<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use PHPUnit\Framework\TestCase;

final class ConcurrentDaemonTest extends TestCase
{
    private string $tempDir = '';

    private string $socketPath = '';

    private string $indexPath = '';

    /** @var resource|null */
    private $daemonProcess = null;

    protected function setUp(): void
    {
        parent::setUp();

        $binary = getenv('FASTSEARCH_BINARY') ?: '';
        if ($binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run concurrency tests.');
        }

        $this->tempDir = sys_get_temp_dir().'/fastsearch-m14-'.bin2hex(random_bytes(6));
        $this->socketPath = $this->tempDir.'/engine.sock';
        $this->indexPath = $this->tempDir.'/indexes';
        mkdir($this->indexPath, 0700, true);

        $this->startDaemon($binary);
    }

    protected function tearDown(): void
    {
        $this->stopDaemon();
        if ($this->tempDir !== '') {
            $this->deleteDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_searches_remain_non_blocking_during_indexing_and_commit(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Seed generation 1 with 1,000 docs including a known needle
        $gen1Docs = [];
        for ($i = 1; $i <= 1000; $i++) {
            $gen1Docs[] = [
                'id' => (string) $i,
                'fields' => [
                    'name' => $i === 42 ? 'Apple iPhone 16 Pro' : "Acme Widget {$i}",
                ],
            ];
        }
        $engine->indexBatch('products', $gen1Docs);
        $commit1 = $engine->commit('products');
        $this->assertSame(1, $commit1['generation']);

        // Launch a background PHP writer that indexes 40,000 docs and commits generation 2
        $writerScript = sprintf(
            'require %s; $e = new %s(new %s(%s, 30000)); '
            .'for ($b = 0; $b < 40; $b++) { $docs = []; '
            .'for ($j = 1; $j <= 1000; $j++) { $id = $b * 1000 + $j; '
            .'$docs[] = ["id" => (string) $id, "fields" => ["name" => $id === 42 ? "Apple iPhone 16 Pro" : ($id === 35000 ? "Apple iPhone 17 Air" : "Nordic Sensor {$id}")]]; } '
            .'$e->indexBatch("products", $docs); } '
            .'$c = $e->commit("products"); echo json_encode($c);',
            var_export(__DIR__.'/../../vendor/autoload.php', true),
            SocketEngine::class,
            SocketConnection::class,
            var_export($this->socketPath, true),
        );

        $writerProc = proc_open(
            [PHP_BINARY, '-r', $writerScript],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($writerProc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);

        // Concurrently execute searches while the background writer is indexing & committing
        $searchCount = 0;
        $maxLatencyMs = 0.0;
        $seenGen1 = false;
        $seenGen2 = false;

        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $t0 = hrtime(true);
            $res = $engine->search('products', 'iphone', 'contains', ['name'], 50);
            $ms = (hrtime(true) - $t0) / 1e6;
            $maxLatencyMs = max($maxLatencyMs, $ms);
            $searchCount++;

            $this->assertContains('42', $res['ids']);
            if (($res['generation'] ?? 0) === 1) {
                $seenGen1 = true;
            } elseif (($res['generation'] ?? 0) === 2) {
                $seenGen2 = true;
                $this->assertContains('35000', $res['ids']);
                break;
            }

            $status = proc_get_status($writerProc);
            if (! $status['running']) {
                // One more search to confirm gen 2 is visible
                $finalRes = $engine->search('products', 'iphone', 'contains', ['name'], 50);
                if (($finalRes['generation'] ?? 0) === 2) {
                    $seenGen2 = true;
                    $this->assertContains('35000', $finalRes['ids']);
                }
                break;
            }
            usleep(5000);
        }

        $writerOut = stream_get_contents($pipes[1]);
        $writerErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($writerProc);

        $this->assertSame(0, $exitCode, "Background writer failed: {$writerErr}");
        $this->assertGreaterThan(5, $searchCount);
        $this->assertTrue($seenGen1 || $seenGen2);
        $this->assertTrue($seenGen2, "Expected generation 2 to become visible; writer output: {$writerOut}");
        $this->assertLessThan(200.0, $maxLatencyMs, 'Search latency spiked during concurrent write/commit.');
    }

    public function test_uncommitted_build_is_cleaned_on_graceful_shutdown(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('products', [
            ['id' => '1', 'fields' => ['name' => 'Committed Product']],
        ]);
        $engine->commit('products');

        // Start an uncommitted build, then shut down gracefully
        $engine->indexBatch('products', [
            ['id' => '2', 'fields' => ['name' => 'Uncommitted Product']],
        ]);

        $this->stopDaemon();

        // Verify any uncommitted build artifacts under .tmp are cleaned up and generation 1 remains intact
        $stale = is_dir($this->indexPath.'/.tmp') ? (glob($this->indexPath.'/.tmp/*') ?: []) : [];
        $this->assertSame([], $stale);
        $binary = (string) getenv('FASTSEARCH_BINARY');
        $this->startDaemon($binary);

        $restarted = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $res = $restarted->search('products', 'Committed', 'contains', ['name'], 10);
        $this->assertSame(['1'], $res['ids']);
    }

    public function test_async_commit_and_compact_jobs_report_status_to_completion(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('async_products', [
            ['id' => '1', 'fields' => ['name' => 'Async Alpha Product']],
            ['id' => '2', 'fields' => ['name' => 'Async Beta Product']],
        ]);

        $commitJob = $engine->commitAsync('async_products');
        $this->assertNotEmpty($commitJob['job_id']);
        $this->assertSame('queued', $commitJob['status']);

        $commitDone = $engine->waitForJob('async_products', $commitJob['job_id'], timeoutSeconds: 10, pollIntervalMs: 20);
        $this->assertSame('succeeded', $commitDone['status']);
        $this->assertSame('commit', $commitDone['op']);
        $this->assertGreaterThanOrEqual(1, $commitDone['generation']);
        $this->assertSame(2, $engine->stats('async_products')['active_docs']);

        // Delete one record and compact asynchronously
        $engine->deleteBatch('async_products', ['2']);
        $engine->commit('async_products');

        $compactJob = $engine->compactAsync('async_products');
        $this->assertNotEmpty($compactJob['job_id']);

        $compactDone = $engine->waitForJob('async_products', $compactJob['job_id'], timeoutSeconds: 10, pollIntervalMs: 20);
        $this->assertSame('succeeded', $compactDone['status']);
        $this->assertSame('compact', $compactDone['op']);
        $this->assertSame(1, $compactDone['active_docs']);

        $stats = $engine->stats('async_products');
        $this->assertSame(1, $stats['active_docs']);
        $this->assertSame(0, $stats['tombstones']);
    }

    public function test_async_job_durability_handles_duplicates_missing_jobs_and_restart(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('durability_products', [
            ['id' => '1', 'fields' => ['name' => 'Durable Widget 1']],
            ['id' => '2', 'fields' => ['name' => 'Durable Widget 2']],
        ]);
        $engine->commit('durability_products');

        // Duplicate async compact submissions must all complete safely with distinct job_ids
        $j1 = $engine->compactAsync('durability_products');
        $j2 = $engine->compactAsync('durability_products');
        $this->assertNotSame($j1['job_id'], $j2['job_id']);

        $r1 = $engine->waitForJob('durability_products', $j1['job_id'], timeoutSeconds: 10, pollIntervalMs: 20);
        $r2 = $engine->waitForJob('durability_products', $j2['job_id'], timeoutSeconds: 10, pollIntervalMs: 20);
        $this->assertSame('succeeded', $r1['status']);
        $this->assertSame('succeeded', $r2['status']);

        // Missing job_id returns JOB_NOT_FOUND cleanly
        try {
            $engine->jobStatus('durability_products', 'job-nonexistent-999');
            $this->fail('Expected JOB_NOT_FOUND exception.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('not found', strtolower($e->getMessage()));
        }

        // Daemon restart preserves committed generation cleanly
        $this->stopDaemon();
        $binary = (string) getenv('FASTSEARCH_BINARY');
        $this->startDaemon($binary);

        $restarted = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $this->assertSame(2, $restarted->stats('durability_products')['active_docs']);
    }

    private function startDaemon(string $binary): void
    {
        $cmd = [$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath];
        $proc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tempDir.'/daemon.out.log', 'a'],
            2 => ['file', $this->tempDir.'/daemon.err.log', 'a'],
        ], $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->daemonProcess = $proc;

        $deadline = microtime(true) + 5.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath);
    }

    private function stopDaemon(): void
    {
        if (! is_resource($this->daemonProcess)) {
            return;
        }
        try {
            $conn = new SocketConnection($this->socketPath, 2000);
            $conn->send(['op' => 'shutdown', 'payload' => []]);
        } catch (\Throwable) {
        }
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($this->daemonProcess);
            if (! $st['running']) {
                break;
            }
            usleep(10000);
        }
        @proc_terminate($this->daemonProcess);
        @proc_close($this->daemonProcess);
        $this->daemonProcess = null;
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (! is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
