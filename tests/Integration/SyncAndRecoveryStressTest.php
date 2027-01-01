<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Concerns\FastSearchable;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\DocumentMapper;
use DevRavik\FastSearch\Indexing\IndexBuilder;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\SyncWorker;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SyncAndRecoveryStressTest extends TestCase
{
    private string $tempDir;

    private string $socketPath;

    private string $indexPath;

    /** @var resource|null */
    private $proc = null;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
        if (! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('FASTSEARCH_BINARY not available for SyncAndRecoveryStressTest.');
        }

        $this->tempDir = sys_get_temp_dir().'/fastsearch-sync-stress-'.bin2hex(random_bytes(5));
        $this->socketPath = $this->tempDir.'/engine.sock';
        $this->indexPath = $this->tempDir.'/indexes';
        mkdir($this->indexPath, 0700, true);

        Schema::create('sync_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('sku');
            $table->timestamps();
        });

        Schema::create(ChangeRepository::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('index_name');
            $table->string('record_id');
            $table->string('operation', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $this->startDaemon($binary);
    }

    protected function tearDown(): void
    {
        $this->stopDaemon();

        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                if ($file instanceof SplFileInfo) {
                    $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
                }
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_sync_worker_stress_handles_burst_updates_deletes_and_duplicate_outbox_events(): void
    {
        $engine = $this->makeEngine();
        $changes = new ChangeRepository(DB::connection());
        $registry = new ModelRegistry([SyncStressProduct::class]);
        $mapper = new DocumentMapper($registry);
        $worker = new SyncWorker($changes, $engine, $registry, $mapper);

        // Insert 400 rows + duplicate outbox events
        $now = gmdate('Y-m-d H:i:s');
        $rows = [];
        for ($i = 1; $i <= 400; $i++) {
            $rows[] = [
                'id' => $i,
                'name' => "StressItem {$i}",
                'sku' => sprintf('SKU-%04d', $i),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('sync_products')->insert($rows);

        for ($i = 1; $i <= 400; $i++) {
            $changes->record('sync_products', (string) $i, ChangeRepository::OP_UPSERT);
            if ($i % 4 === 0) {
                // Duplicate event should be coalesced idempotently
                $changes->record('sync_products', (string) $i, ChangeRepository::OP_UPSERT);
            }
        }

        // Update 100 records and delete 50 records before worker drains the outbox
        DB::table('sync_products')->whereBetween('id', [1, 100])->update(['name' => 'UpdatedFlagship']);
        DB::table('sync_products')->whereBetween('id', [351, 400])->delete();
        for ($i = 351; $i <= 400; $i++) {
            $changes->record('sync_products', (string) $i, ChangeRepository::OP_DELETE);
        }

        $totalProcessed = 0;
        do {
            $batchResult = $worker->process(150);
            $this->assertSame(0, $batchResult['failed']);
            $totalProcessed += $batchResult['processed'];
        } while ($batchResult['processed'] > 0);

        $this->assertGreaterThan(0, $totalProcessed);
        $this->assertSame(0, DB::table(ChangeRepository::TABLE)->count());

        $stats = $engine->stats('sync_products');
        $this->assertSame(350, $stats['active_docs']);

        $updated = $engine->search('sync_products', 'updatedflagship', 'exact', ['name'], 200);
        $this->assertSame(100, $updated['total_candidates']);

        $deleted = $engine->search('sync_products', 'SKU-0375', 'exact', ['sku'], 10);
        $this->assertSame([], $deleted['ids']);
    }

    public function test_sync_worker_recovers_after_transient_engine_outage(): void
    {
        $changes = new ChangeRepository(DB::connection());
        $registry = new ModelRegistry([SyncStressProduct::class]);
        $mapper = new DocumentMapper($registry);

        $now = gmdate('Y-m-d H:i:s');
        DB::table('sync_products')->insert([
            ['id' => 1, 'name' => 'OutageRecovery Phone', 'sku' => 'REC-1', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $changes->record('sync_products', '1', ChangeRepository::OP_UPSERT);

        // Simulate daemon outage
        $this->stopDaemon();

        $offlineEngine = $this->makeEngine(timeoutMs: 500);
        $worker = new SyncWorker($changes, $offlineEngine, $registry, $mapper, maxAttempts: 5);
        $failedRun = $worker->process(50);

        $this->assertSame(1, $failedRun['failed']);
        $row = DB::table(ChangeRepository::TABLE)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertNotEmpty($row->last_error);

        // Bring daemon back online and retry
        $binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
        $this->startDaemon($binary);

        $onlineWorker = new SyncWorker($changes, $this->makeEngine(), $registry, $mapper, maxAttempts: 5);
        $recovered = $onlineWorker->process(50);

        $this->assertSame(0, $recovered['failed']);
        $this->assertSame(1, $recovered['upserted']);
        $this->assertSame(0, DB::table(ChangeRepository::TABLE)->count());

        $res = $this->makeEngine()->search('sync_products', 'outagerecovery', 'contains', ['name'], 10);
        $this->assertSame(['1'], $res['ids']);
    }

    public function test_online_rebuild_and_crash_leftover_tmp_recovery_preserves_committed_generation(): void
    {
        $engine = $this->makeEngine();
        $registry = new ModelRegistry([SyncStressProduct::class]);
        $mapper = new DocumentMapper($registry);
        $builder = new IndexBuilder($engine, $registry, $mapper);

        $now = gmdate('Y-m-d H:i:s');
        DB::table('sync_products')->insert([
            ['id' => 1, 'name' => 'Alpha Generation One', 'sku' => 'GEN-1', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 2, 'name' => 'Beta Generation One', 'sku' => 'GEN-2', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->assertSame(2, $builder->build(SyncStressProduct::class));

        // Simulate an interrupted uncommitted rebuild before daemon restart
        $engine->indexBatch('sync_products', [
            ['id' => '999', 'fields' => ['name' => 'Uncommitted Interrupted Record', 'sku' => 'INT-999']],
        ]);

        $this->stopDaemon();
        $stale = is_dir($this->indexPath.'/.tmp') ? (glob($this->indexPath.'/.tmp/*') ?: []) : [];
        $this->assertSame([], $stale);

        $binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
        $this->startDaemon($binary);

        $resBefore = $this->makeEngine()->search('sync_products', 'alpha', 'contains', ['name'], 10);
        $this->assertSame(['1'], $resBefore['ids']);
        $this->assertSame([], $this->makeEngine()->search('sync_products', 'interrupted', 'contains', ['name'], 10)['ids']);

        // Online rebuild + compact transitions cleanly to new dataset
        DB::table('sync_products')->where('id', 1)->update(['name' => 'Alpha Rebuilt']);
        DB::table('sync_products')->where('id', 2)->delete();

        $this->makeEngine()->deleteBatch('sync_products', ['2']);
        $this->assertSame(1, $builder->build(SyncStressProduct::class));
        $this->makeEngine()->compact('sync_products');

        $resAfter = $this->makeEngine()->search('sync_products', 'rebuilt', 'contains', ['name'], 10);
        $this->assertSame(['1'], $resAfter['ids']);
        $this->assertSame(1, $this->makeEngine()->stats('sync_products')['active_docs']);
    }

    public function test_streaming_temp_disk_limit_returns_error_and_preserves_prior_generation(): void
    {
        // Restart daemon with tight 1 MiB temp disk limit and 1 MiB memory budget
        $this->stopDaemon();
        $binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
        if (file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }
        $proc = proc_open(
            [$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath, '--memory-budget-mb', '1', '--max-temp-mb', '1'],
            [0 => ['pipe', 'r'], 1 => ['file', $this->tempDir.'/stdout.log', 'a'], 2 => ['file', $this->tempDir.'/stderr.log', 'a']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->proc = $proc;
        $deadline = microtime(true) + 5.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath);

        $engine = $this->makeEngine();
        $engine->indexBatch('sync_products', [
            ['id' => '1', 'fields' => ['name' => 'Preserved Baseline Record', 'sku' => 'BASE-1']],
        ]);
        $engine->commit('sync_products');

        // Push > 1 MiB of text across batches to trigger TEMP_LIMIT_EXCEEDED cleanly
        $hitTempLimit = false;
        $bigPayload = str_repeat('alphabetical-token-padding-', 80);
        try {
            for ($b = 0; $b < 15; $b++) {
                $docs = [];
                for ($i = 1; $i <= 100; $i++) {
                    $id = ($b * 100) + $i + 10;
                    $docs[] = [
                        'id' => (string) $id,
                        'fields' => ['name' => "Overflow {$id} {$bigPayload}", 'sku' => "OVF-{$id}"],
                    ];
                }
                $engine->indexBatch('sync_products', $docs);
            }
            $engine->commit('sync_products');
        } catch (FastSearchException $e) {
            $hitTempLimit = str_contains($e->getMessage(), 'temp') || str_contains($e->getMessage(), 'limit') || str_contains($e->getMessage(), 'Temporary');
        }

        $this->assertTrue($hitTempLimit, 'Expected TEMP_LIMIT_EXCEEDED when exceeding --max-temp-mb 1');

        // Committed baseline generation must remain intact and searchable
        $res = $engine->search('sync_products', 'preserved', 'contains', ['name'], 10);
        $this->assertSame(['1'], $res['ids']);
    }

    private function makeEngine(int $timeoutMs = 5000): EngineInterface
    {
        return new SocketEngine(new SocketConnection($this->socketPath, $timeoutMs));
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

        $proc = proc_open([$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->proc = $proc;

        $deadline = microtime(true) + 5.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath);
    }

    private function stopDaemon(): void
    {
        if (is_resource($this->proc)) {
            if (file_exists($this->socketPath)) {
                try {
                    (new SocketConnection($this->socketPath, 1000))->send(['op' => 'shutdown']);
                    $deadline = microtime(true) + 2.0;
                    while (microtime(true) < $deadline) {
                        $status = proc_get_status($this->proc);
                        if (! $status['running']) {
                            break;
                        }
                        usleep(10000);
                    }
                } catch (\Throwable) {
                }
            }
            @proc_terminate($this->proc);
            @proc_close($this->proc);
            $this->proc = null;
        }
    }
}

final class SyncStressProduct extends Model
{
    use FastSearchable;

    protected $table = 'sync_products';

    protected $guarded = [];

    public function fastSearchIndexName(): string
    {
        return 'sync_products';
    }

    /**
     * @return array<string, mixed>
     */
    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => ['name', 'sku'],
        ];
    }
}
