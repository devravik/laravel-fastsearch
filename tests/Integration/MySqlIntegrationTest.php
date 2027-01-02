<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Query\QueryPlanner;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\SyncWorker;
use DevRavik\FastSearch\Tests\Fixtures\Product;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * End-to-end integration tests against a real MySQL/MariaDB server and live fastsearchd.
 *
 * Configure via environment variables (no credentials are hardcoded):
 * - FASTSEARCH_MYSQL_DATABASE
 * - FASTSEARCH_MYSQL_HOST (default 127.0.0.1)
 * - FASTSEARCH_MYSQL_PORT (default 3306)
 * - FASTSEARCH_MYSQL_USERNAME
 * - FASTSEARCH_MYSQL_PASSWORD
 * - FASTSEARCH_BINARY
 */
final class MySqlIntegrationTest extends TestCase
{
    private string $tempDir = '';

    private string $socketPath = '';

    private string $indexPath = '';

    /** @var resource|null */
    private $proc = null;

    protected function defineEnvironment($app): void
    {
        $database = getenv('FASTSEARCH_MYSQL_DATABASE');
        if (! is_string($database) || $database === '') {
            return;
        }

        $app['config']->set('database.default', 'mysql_testing');
        $app['config']->set('database.connections.mysql_testing', [
            'driver' => 'mysql',
            'host' => getenv('FASTSEARCH_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('FASTSEARCH_MYSQL_PORT') ?: 3306),
            'database' => $database,
            'username' => getenv('FASTSEARCH_MYSQL_USERNAME') ?: 'root',
            'password' => getenv('FASTSEARCH_MYSQL_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]);
        $app['config']->set('fastsearch.models', [Product::class]);
        $app['config']->set('fastsearch.sync.driver', 'outbox');
        $app['config']->set('fastsearch.sync.max_attempts', 3);
    }

    protected function setUp(): void
    {
        $database = getenv('FASTSEARCH_MYSQL_DATABASE');
        $binary = getenv('FASTSEARCH_BINARY');

        if (! is_string($database) || $database === '' || ! is_string($binary) || ! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_MYSQL_DATABASE and FASTSEARCH_BINARY to run MySQL/MariaDB + fastsearchd integration tests.');
        }

        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/fastsearch-mysql-'.bin2hex(random_bytes(6));
        $this->socketPath = $this->tempDir.'/engine.sock';
        $this->indexPath = $this->tempDir.'/indexes';
        mkdir($this->indexPath, 0700, true);

        $this->startDaemon($binary);

        $this->app->instance(
            EngineInterface::class,
            new SocketEngine(new SocketConnection($this->socketPath, 2000))
        );

        Schema::dropIfExists(ChangeRepository::TABLE);
        Schema::dropIfExists('products');

        Schema::create('products', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('sku');
            $table->string('status')->default('active')->index();
            $table->unsignedInteger('category_id')->default(1)->index();
            $table->integer('price')->default(0);
            $table->string('secret_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    protected function tearDown(): void
    {
        if (getenv('FASTSEARCH_MYSQL_DATABASE')) {
            try {
                Schema::dropIfExists(ChangeRepository::TABLE);
                Schema::dropIfExists('products');
            } catch (\Throwable $e) {
                // ignore teardown errors if connection was skipped
            }
        }

        $this->stopDaemon();

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_end_to_end_mysql_fastsearchd_search_rollback_and_sync(): void
    {
        $changes = $this->app->make(ChangeRepository::class);
        $manager = $this->app->make(FastSearchManager::class);
        $worker = $this->app->make(SyncWorker::class);

        // 1. Rolled-back InnoDB transaction leaves zero outbox rows.
        try {
            DB::transaction(function (): void {
                Product::query()->create([
                    'tenant_id' => 1,
                    'name' => 'Rolled Back Phone',
                    'sku' => 'RB-99',
                ]);
                throw new RuntimeException('Simulated rollback');
            });
        } catch (RuntimeException $e) {
            // expected
        }
        $this->assertSame(0, $changes->pendingCount());

        // 2. Seed records across tenants, soft deletes, Unicode, and SQL wildcard literals.
        $p1 = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Apple iPhone 16 Pro',
            'description' => '50% brighter OLED display',
            'sku' => 'APL-IP16',
            'status' => 'active',
            'category_id' => 10,
            'price' => 1000,
            'secret_token' => 'never-index-me',
        ]);
        $p2 = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Samsung Galaxy S25',
            'description' => 'Flagship foo_bar phone',
            'sku' => 'SAM-S25',
            'status' => 'active',
            'category_id' => 10,
            'price' => 900,
            'secret_token' => 'never-index-me-2',
        ]);
        Product::query()->create([
            'tenant_id' => 2,
            'name' => 'Apple iPhone 16 Tenant 2',
            'description' => 'Isolated tenant record',
            'sku' => 'APL-T2',
            'status' => 'active',
            'category_id' => 10,
            'price' => 1100,
            'secret_token' => 'never-index-me-3',
        ]);
        $trashed = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Apple iPhone 14 Deleted',
            'description' => 'Soft deleted',
            'sku' => 'APL-IP14',
            'status' => 'active',
            'category_id' => 10,
            'price' => 600,
            'secret_token' => 'never-index-me-4',
        ]);
        $trashed->delete();
        Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Café Latte Mug',
            'description' => 'Ceramic cup',
            'sku' => 'MUG-01',
            'status' => 'inactive',
            'category_id' => 20,
            'price' => 25,
            'secret_token' => 'never-index-me-5',
        ]);

        // 3. Process outbox through SyncWorker into live fastsearchd.
        $sync = $worker->process(100);
        $this->assertSame(0, $sync['failed']);
        $this->assertSame(0, $changes->pendingCount());
        $this->assertSame(1, $sync['deleted']);

        // 4. Verify non-searchable secret_token cannot be searched directly or found in index.
        try {
            $manager->engine()->search('products', 'never-index-me', 'contains', ['secret_token'], 50);
            $this->fail('Expected FIELD_NOT_SEARCHABLE for non-searchable field.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('FIELD_NOT_SEARCHABLE', $e->getMessage());
        }

        // 5. Differential search tests on live MySQL/MariaDB + live fastsearchd.
        $page = Product::query()
            ->where('tenant_id', 1)
            ->where('status', 'active')
            ->fastSearch('iphone')
            ->orderBy('id')
            ->paginate(1);

        $this->assertSame(QueryPlanner::STRATEGY_NATIVE, $manager->lastResolution()['strategy'] ?? null);
        $this->assertSame(1, $page->total());
        $this->assertSame(['APL-IP16'], $page->pluck('sku')->all());

        // Literal SQL wildcards escaped cleanly on MySQL/MariaDB
        $this->assertSame(['APL-IP16'], Product::query()->fastSearch('50%')->pluck('sku')->all());
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('foo_bar')->pluck('sku')->all());

        // Exact, prefix, tokens, and UTF-8
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('SAM-S25', ['sku'], 'exact')->pluck('sku')->all());
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('sam gal', ['name'], 'prefix')->pluck('sku')->all());
        $this->assertSame(['APL-IP16', 'APL-T2'], Product::query()->fastSearch('16 apple', ['name'], 'tokens')->orderBy('id')->pluck('sku')->all());
        $this->assertSame(['MUG-01'], Product::query()->fastSearch('Café', ['name'])->pluck('sku')->all());

        // 6. Update & delete sync idempotently
        $p1->update(['name' => 'Apple iPhone 17 Ultra']);
        $p2->delete();
        $sync2 = $worker->process(100);
        $this->assertSame(2, $sync2['processed']);
        $this->assertSame(1, $sync2['upserted']);
        $this->assertSame(1, $sync2['deleted']);
        $this->assertSame(['APL-IP16'], Product::query()->where('tenant_id', 1)->fastSearch('17 ultra')->pluck('sku')->all());
        $this->assertSame([], Product::query()->fastSearch('galaxy')->pluck('sku')->all());

        // 7. Reindex from authoritative DB via IndexManager
        $reindexed = $manager->indexes()->reindex(Product::class);
        $this->assertSame(3, $reindexed);
        $this->assertTrue((bool) $manager->indexes()->verify(Product::class)['valid']);
    }

    private function startDaemon(string $binary): void
    {
        $cmd = [$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath];
        $proc = proc_open(
            $cmd,
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->tempDir.'/stdout.log', 'a'],
                2 => ['file', $this->tempDir.'/stderr.log', 'a'],
            ],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->proc = $proc;

        $deadline = microtime(true) + 3.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath);
    }

    private function stopDaemon(): void
    {
        if (is_resource($this->proc)) {
            try {
                (new SocketConnection($this->socketPath, 500))->send(['op' => 'shutdown', 'payload' => []]);
            } catch (\Throwable $e) {
                // ignore if already stopped
            }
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
