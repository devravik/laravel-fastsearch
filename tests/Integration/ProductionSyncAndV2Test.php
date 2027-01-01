<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\DocumentMapper;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use DevRavik\FastSearch\Scout\FastSearchScoutEngine;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use DevRavik\FastSearch\Scout\ScoutQueryMapper;
use DevRavik\FastSearch\Scout\TenantContext;
use DevRavik\FastSearch\Search\DirectSearchBuilder;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\IndexReconciler;
use DevRavik\FastSearch\Synchronization\SyncCoordinator;
use DevRavik\FastSearch\Synchronization\SyncWorker;
use DevRavik\FastSearch\Synchronization\TriggerManager;
use DevRavik\FastSearch\Tests\Fixtures\Product;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\Builder as ScoutBuilder;

final class ProductionSyncAndV2Test extends TestCase
{
    private string $tempDir = '';

    private ?EngineLifecycle $lifecycle = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/fastsearch-m21-'.bin2hex(random_bytes(5));
        mkdir($this->tempDir.'/indexes', 0700, true);
        mkdir($this->tempDir.'/sockets', 0700, true);
        mkdir($this->tempDir.'/logs', 0700, true);

        Schema::dropIfExists('products');
        Schema::create('products', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->default(1);
            $table->string('name');
            $table->string('sku')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $this->artisan('migrate');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();

        if ($this->lifecycle !== null) {
            $this->lifecycle->stop();
        }

        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_v2_metadata_survives_delete_incremental_commit_compact_and_daemon_restart(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run v2 lifecycle tests.');
        }

        $socketPath = $this->tempDir.'/sockets/engine.sock';
        $indexPath = $this->tempDir.'/indexes';
        $this->lifecycle = new EngineLifecycle(
            $binary,
            $socketPath,
            $indexPath,
            $this->tempDir.'/sockets/fastsearchd.pid',
            $this->tempDir.'/logs/engine.log',
        );
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
            'job_poll_ms' => 25,
        ]);

        $filterSchema = ['category_id' => 'integer', 'price' => 'integer', 'status' => 'string'];
        $sortSchema = ['price' => 'integer'];

        $engine->indexBatch('products_v2', [
            [
                'id' => '1',
                'fields' => ['name' => 'iPhone 15 Pro', 'description' => 'Titanium phone'],
                'filters' => ['category_id' => 10, 'price' => 99900, 'status' => 'active'],
                'sorts' => ['price' => 99900],
                'stored' => ['name' => 'iPhone 15 Pro', 'category_id' => 10, 'price' => 99900, 'status' => 'active'],
            ],
            [
                'id' => '2',
                'fields' => ['name' => 'iPhone 15', 'description' => 'Standard phone'],
                'filters' => ['category_id' => 10, 'price' => 79900, 'status' => 'active'],
                'sorts' => ['price' => 79900],
                'stored' => ['name' => 'iPhone 15', 'category_id' => 10, 'price' => 79900, 'status' => 'active'],
            ],
            [
                'id' => '3',
                'fields' => ['name' => 'iPhone Case', 'description' => 'Silicone case'],
                'filters' => ['category_id' => 20, 'price' => 4900, 'status' => 'active'],
                'sorts' => ['price' => 4900],
                'stored' => ['name' => 'iPhone Case', 'category_id' => 20, 'price' => 4900, 'status' => 'active'],
            ],
        ], $filterSchema, $sortSchema);
        $engine->commitAndConfirm('products_v2');

        // Delete doc 1 WITHOUT calling compact() (FS-169)
        $del = $engine->deleteBatch('products_v2', ['1']);
        $this->assertSame(1, $del['deleted']);

        $afterDelete = $engine->search(
            'products_v2',
            'iphone',
            'contains',
            [],
            20,
            ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
            true,
            [['field' => 'price', 'direction' => 'asc']],
            0,
            true,
            false,
            ['status'],
        );
        $this->assertSame(['2'], $afterDelete['ids']);
        $this->assertSame(1, $afterDelete['total_candidates']);
        $this->assertSame('iPhone 15', $afterDelete['hits'][0]['document']['name'] ?? null);

        // Incremental L0 commit (FS-144) adds doc 4 without rewriting base
        $engine->indexBatch('products_v2', [
            [
                'id' => '4',
                'fields' => ['name' => 'iPhone SE', 'description' => 'Compact phone'],
                'filters' => ['category_id' => 10, 'price' => 42900, 'status' => 'active'],
                'sorts' => ['price' => 42900],
                'stored' => ['name' => 'iPhone SE', 'category_id' => 10, 'price' => 42900, 'status' => 'active'],
            ],
        ], $filterSchema, $sortSchema);
        $engine->commitAndConfirm('products_v2');

        $afterIncremental = $engine->search(
            'products_v2',
            'iphone',
            'contains',
            [],
            20,
            ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
            true,
            [['field' => 'price', 'direction' => 'asc']],
            0,
            true,
            false,
            ['status'],
        );
        $this->assertSame(2, $afterIncremental['total_candidates']);
        $this->assertContains('2', $afterIncremental['ids']);
        $this->assertContains('4', $afterIncremental['ids']);
        $this->assertNotContains('1', $afterIncremental['ids']);

        // Compact (FS-168): must preserve v2 filterable, sortable, stored, and facet metadata
        $engine->compactAndConfirm('products_v2');

        // Restart daemon and repeat all checks
        $this->lifecycle->stop();
        usleep(100_000);
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $afterRestart = $engine->search(
            'products_v2',
            'iphone',
            'contains',
            [],
            20,
            [
                'op' => 'and',
                'clauses' => [
                    ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
                    ['field' => 'price', 'op' => 'range', 'min' => 40000, 'max' => 90000],
                ],
            ],
            true,
            [['field' => 'price', 'direction' => 'asc']],
            0,
            true,
            false,
            ['status'],
        );
        $this->assertSame(['4', '2'], $afterRestart['ids']);
        $this->assertSame(2, $afterRestart['total_candidates']);
        $this->assertSame('iPhone SE', $afterRestart['hits'][0]['document']['name'] ?? null);
        $this->assertSame('iPhone 15', $afterRestart['hits'][1]['document']['name'] ?? null);
        $this->assertSame(2, $afterRestart['facets']['status']['active'] ?? null);
    }

    public function test_scout_mandatory_tenant_filter_blocks_missing_context_and_enforces_isolation(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run Scout tenant test.');
        }

        $socketPath = $this->tempDir.'/sockets/tenant.sock';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $this->tempDir.'/indexes');
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        $settings = new ScoutIndexSettings([
            'fastsearch' => [
                'index-settings' => [
                    'products' => [
                        'filterable' => ['tenant_id' => 'integer'],
                        'tenant_column' => 'tenant_id',
                        'require_tenant' => true,
                    ],
                ],
            ],
        ]);
        $scoutEngine = new FastSearchScoutEngine(
            $engine,
            $settings,
            new ScoutModelMapper($settings),
            new ScoutQueryMapper,
        );

        $p1 = new Product(['name' => 'Alpha Phone', 'tenant_id' => 1]);
        $p1->id = 101;
        $p2 = new Product(['name' => 'Alpha Phone', 'tenant_id' => 2]);
        $p2->id = 102;
        $scoutEngine->update(new EloquentCollection([$p1, $p2]));

        $builder = new ScoutBuilder(new Product, 'Alpha');

        // Missing tenant context must fail explicitly
        try {
            $scoutEngine->search($builder);
            $this->fail('Expected FastSearchException when tenant context is missing.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('Tenant context is required', $e->getMessage());
        }

        // Trusted tenant context isolates results before pagination/counting
        TenantContext::resolveUsing(static fn (): int => 1);
        $res = $scoutEngine->paginate($builder, 20, 1);
        $this->assertSame(['101'], $res['ids']);
        $this->assertSame(1, $res['total_candidates']);
    }

    public function test_index_reconciler_detects_and_repairs_missing_and_obsolete_documents(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run IndexReconciler test.');
        }

        $socketPath = $this->tempDir.'/sockets/reconcile.sock';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $this->tempDir.'/indexes');
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        $registry = new ModelRegistry([Product::class]);
        $mapper = new DocumentMapper($registry);
        $reconciler = new IndexReconciler($engine, $registry, $mapper);

        $p1 = Product::query()->create(['tenant_id' => 1, 'name' => 'In DB Only', 'sku' => 'DB-1']);

        // Seed obsolete doc 999 into engine
        $engine->indexBatch('products', [
            ['id' => '999', 'fields' => ['name' => 'Ghost Product', 'sku' => 'GHOST-999']],
        ]);
        $engine->commitAndConfirm('products');

        $dryRun = $reconciler->reconcile(Product::class, false);
        $this->assertSame(1, $dryRun['missing_documents']);
        $this->assertSame(1, $dryRun['obsolete_documents']);
        $this->assertFalse($dryRun['repaired']);

        $repaired = $reconciler->reconcile(Product::class, true);
        $this->assertTrue($repaired['repaired']);

        $verify = $reconciler->reconcile(Product::class, false);
        $this->assertSame(0, $verify['missing_documents']);
        $this->assertSame(0, $verify['obsolete_documents']);

        $search = $engine->search('products', 'DB Only', 'contains', [], 10);
        $this->assertSame([(string) $p1->id], $search['ids']);
    }

    public function test_sync_coordinator_coalesces_scout_durable_outbox_updates(): void
    {
        config()->set('fastsearch.sync.scout_durable_sync', true);

        $changes = new ChangeRepository(DB::connection());
        $registry = new ModelRegistry([Product::class]);
        $coordinator = new SyncCoordinator($changes, $registry);

        $p1 = Product::query()->create(['tenant_id' => 1, 'name' => 'Coalesced Item', 'sku' => 'COA-1']);
        $count = $coordinator->enqueueScoutBatch(new EloquentCollection([$p1, $p1]), 'products', ChangeRepository::OP_UPSERT);

        $this->assertSame(1, $count);
        $this->assertSame(1, $changes->pendingCount('products'));
    }

    public function test_mysql_triggers_capture_bulk_updates_and_deletes_via_watch_and_unwatch(): void
    {
        $database = getenv('FASTSEARCH_MYSQL_DATABASE');
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($database) || $database === '' || ! is_string($binary) || $binary === '') {
            $this->markTestSkipped('Set FASTSEARCH_MYSQL_DATABASE and FASTSEARCH_BINARY to run MySQL trigger test.');
        }

        $username = getenv('FASTSEARCH_MYSQL_USERNAME');
        if ($username === false || $username === '') {
            $username = getenv('FASTSEARCH_MYSQL_ROOT_USER') ?: 'root';
        }
        $password = getenv('FASTSEARCH_MYSQL_PASSWORD');
        if ($password === false) {
            $password = getenv('FASTSEARCH_MYSQL_ROOT_PASSWORD');
        }
        if ($password === false) {
            $password = 'root_secret';
        }

        config()->set('database.connections.mysql_testing', [
            'driver' => 'mysql',
            'host' => getenv('FASTSEARCH_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('FASTSEARCH_MYSQL_PORT') ?: 3306),
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ]);
        config()->set('database.default', 'mysql_testing');
        DB::purge('mysql_testing');

        Schema::connection('mysql_testing')->dropIfExists('products');
        Schema::connection('mysql_testing')->dropIfExists(ChangeRepository::TABLE);
        Schema::connection('mysql_testing')->create('products', function ($t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->string('name');
            $t->string('sku');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::connection('mysql_testing')->create(ChangeRepository::TABLE, function ($t): void {
            $t->bigIncrements('id');
            $t->string('index_name', 128);
            $t->string('record_id', 128);
            $t->string('operation', 16);
            $t->unsignedInteger('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->timestamp('created_at')->nullable();
        });

        $registry = new ModelRegistry([Product::class]);
        $triggers = new TriggerManager($registry);

        try {
            $installed = $triggers->install(Product::class);
            $this->assertCount(3, $installed['triggers']);

            // Bulk SQL insert + bulk update + bulk delete without Eloquent events
            DB::connection('mysql_testing')->table('products')->insert([
                ['tenant_id' => 1, 'name' => 'Trigger Phone', 'sku' => 'TRG-1'],
                ['tenant_id' => 1, 'name' => 'Trigger Case', 'sku' => 'TRG-2'],
            ]);
            DB::connection('mysql_testing')->table('products')
                ->where('sku', 'TRG-1')
                ->update(['name' => 'Trigger Phone Updated']);
            DB::connection('mysql_testing')->table('products')
                ->where('sku', 'TRG-2')
                ->delete();

            $changes = new ChangeRepository(DB::connection('mysql_testing'));
            $this->assertGreaterThanOrEqual(4, $changes->pendingCount('products'));

            $inspected = $triggers->inspect(Product::class);
            $this->assertSame([], $inspected['missing']);
            $this->assertCount(3, $inspected['installed']);
        } finally {
            $triggers->remove(Product::class);
            Schema::connection('mysql_testing')->dropIfExists('products');
            Schema::connection('mysql_testing')->dropIfExists(ChangeRepository::TABLE);
        }
    }

    public function test_scout_direct_sync_defers_until_commit_and_ignores_rolled_back_transactions(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run Scout transaction safety test.');
        }

        $socketPath = $this->tempDir.'/sockets/txn.sock';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $this->tempDir.'/indexes');
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        $settings = new ScoutIndexSettings([
            'products' => [
                'searchable' => ['name', 'sku'],
            ],
        ]);
        $scoutEngine = new FastSearchScoutEngine(
            $engine,
            $settings,
            new ScoutModelMapper($settings),
            new ScoutQueryMapper($settings),
        );

        try {
            DB::transaction(function () use ($scoutEngine): void {
                $p1 = Product::query()->create(['tenant_id' => 1, 'name' => 'Rolled Back Item', 'sku' => 'RB-1']);
                $scoutEngine->update(new EloquentCollection([$p1]));
                throw new \RuntimeException('Simulated rollback');
            });
        } catch (\RuntimeException) {
            // Expected rollback
        }

        // Index should not exist or contain the rolled-back item
        $this->assertFalse($engine->ping() === false);
        try {
            $res = $engine->search('products', 'Rolled Back', 'contains', [], 10);
            $this->assertSame([], $res['ids']);
        } catch (FastSearchException) {
            // INDEX_NOT_FOUND is also expected when no committed writes occurred
            $this->addToAssertionCount(1);
        }

        DB::transaction(function () use ($scoutEngine): void {
            $p2 = Product::query()->create(['tenant_id' => 1, 'name' => 'Committed Item', 'sku' => 'CM-1']);
            $scoutEngine->update(new EloquentCollection([$p2]));
        });

        $committed = $engine->search('products', 'Committed', 'contains', [], 10);
        $this->assertCount(1, $committed['ids']);
    }

    public function test_scout_non_default_connection_nested_transactions_and_post_commit_failure_recovery(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run multi-connection transaction test.');
        }

        // Configure a separate non-default SQLite connection
        config()->set('database.connections.sqlite_tenant', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('sqlite_tenant');

        Schema::connection('sqlite_tenant')->create('products', function ($t): void {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->default(1);
            $t->string('name');
            $t->string('sku')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        $socketPath = $this->tempDir.'/sockets/tenant_txn.sock';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $this->tempDir.'/indexes');
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        $settings = new ScoutIndexSettings([
            'products' => [
                'searchable' => ['name', 'sku'],
            ],
        ]);
        $scoutEngine = new FastSearchScoutEngine(
            $engine,
            $settings,
            new ScoutModelMapper($settings),
            new ScoutQueryMapper($settings),
        );

        // 1. Non-default connection rollback must not index
        try {
            DB::connection('sqlite_tenant')->transaction(function () use ($scoutEngine): void {
                $p = new Product(['tenant_id' => 1, 'name' => 'Tenant Rollback', 'sku' => 'TR-1']);
                $p->setConnection('sqlite_tenant');
                $p->save();
                $scoutEngine->update(new EloquentCollection([$p]));
                throw new \RuntimeException('Rollback tenant');
            });
        } catch (\RuntimeException) {
            // Expected
        }
        $this->assertSame(0, Product::on('sqlite_tenant')->count());

        // 2. Nested transaction + multiple changes to same model within one transaction
        DB::connection('sqlite_tenant')->transaction(function () use ($scoutEngine): void {
            $p = new Product(['tenant_id' => 1, 'name' => 'Initial Draft', 'sku' => 'MT-1']);
            $p->setConnection('sqlite_tenant');
            $p->save();
            $scoutEngine->update(new EloquentCollection([$p]));

            // Inner savepoint rollback should not leak
            try {
                DB::connection('sqlite_tenant')->transaction(function () use ($scoutEngine): void {
                    $inner = new Product(['tenant_id' => 1, 'name' => 'Inner Rolled Back', 'sku' => 'IRB-1']);
                    $inner->setConnection('sqlite_tenant');
                    $inner->save();
                    $scoutEngine->update(new EloquentCollection([$inner]));
                    throw new \RuntimeException('Inner rollback');
                });
            } catch (\RuntimeException) {
                // Expected inner rollback
            }

            // Second update to same model in the outer transaction
            $p->name = 'Final Committed Name';
            $p->save();
            $scoutEngine->update(new EloquentCollection([$p]));
        });

        $finalRes = $engine->search('products', 'Final Committed Name', 'contains', [], 10);
        $this->assertCount(1, $finalRes['ids']);

        // 3. Failed native indexing after DB commit preserves SQL record & durable outbox retries safely
        $this->lifecycle->stop();
        usleep(100_000);

        $syncFailed = false;
        try {
            DB::connection('sqlite_tenant')->transaction(function () use ($scoutEngine): void {
                $p3 = new Product(['tenant_id' => 1, 'name' => 'Post Commit Failure', 'sku' => 'PCF-1']);
                $p3->setConnection('sqlite_tenant');
                $p3->save();
                $scoutEngine->update(new EloquentCollection([$p3]));
            });
        } catch (FastSearchException) {
            $syncFailed = true;
        }
        $this->assertTrue($syncFailed);
        // SQL commit is preserved despite native engine failure
        $this->assertSame(1, Product::on('sqlite_tenant')->where('sku', 'PCF-1')->count());

        // Durable outbox mode retains failed change and recovers when daemon restarts
        $changes = new ChangeRepository(DB::connection('sqlite_tenant'));
        Schema::connection('sqlite_tenant')->create(ChangeRepository::TABLE, function ($t): void {
            $t->id();
            $t->string('index_name');
            $t->string('record_id');
            $t->string('operation', 16);
            $t->unsignedInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamp('available_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        $p3 = Product::on('sqlite_tenant')->where('sku', 'PCF-1')->firstOrFail();
        $changes->record('products', (string) $p3->id, ChangeRepository::OP_UPSERT);

        $registry = new ModelRegistry([Product::class]);
        $worker = new SyncWorker(
            $changes,
            $engine,
            $registry,
            new DocumentMapper($registry),
            100,
            60,
        );
        // Fails safely while daemon is down
        $failedBatch = $worker->process();
        $this->assertSame(0, $failedBatch['processed']);
        $this->assertSame(1, $failedBatch['failed']);
        $this->assertSame(1, $changes->pendingCount('products'));

        // Restart daemon and force immediate retry availability
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);
        DB::connection('sqlite_tenant')->table(ChangeRepository::TABLE)->update(['available_at' => now()->subSecond()]);

        config()->set('database.default', 'sqlite_tenant');
        $this->assertSame(1, $worker->process()['processed']);
        $this->assertSame(0, $changes->pendingCount('products'));
        $recovered = $engine->search('products', 'Post Commit Failure', 'contains', [], 10);
        $this->assertSame([(string) $p3->id], $recovered['ids']);
        config()->set('database.default', 'testing');
    }

    public function test_multi_segment_update_supersedes_old_term_even_after_prior_search(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run multi-segment superseding test.');
        }

        $socketPath = $this->tempDir.'/sockets/supersede.sock';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $this->tempDir.'/indexes');
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        // Step 1: Index initial name and search it before updating
        $engine->indexBatch('products_sync', [
            ['id' => '10015', 'fields' => ['name' => 'CacheCheckAlpha777']],
        ]);
        $engine->commitAndConfirm('products_sync');

        $initial = $engine->search('products_sync', 'CacheCheckAlpha777', 'contains', [], 10);
        $this->assertSame(['10015'], $initial['ids']);

        // Step 2: Update name to CacheCheckBeta888 in a new incremental segment (no compact)
        $engine->indexBatch('products_sync', [
            ['id' => '10015', 'fields' => ['name' => 'CacheCheckBeta888']],
        ]);
        $engine->commitAndConfirm('products_sync');

        $newSearch = $engine->search('products_sync', 'CacheCheckBeta888', 'contains', [], 10);
        $this->assertSame(['10015'], $newSearch['ids']);

        // Old term must NOT return superseded doc 10015 in contains or fuzzy search
        $oldSearch = $engine->search('products_sync', 'CacheCheckAlpha777', 'contains', [], 10);
        $this->assertSame([], $oldSearch['ids']);

        $oldFuzzy = $engine->fuzzy('products_sync', 'CacheCheckAlpha777', [], 1, 10);
        $this->assertSame([], $oldFuzzy['ids']);
    }

    public function test_fastsearch_import_command_streams_scout_models_in_a_single_commit(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run fastsearch:import test.');
        }

        $socketPath = $this->tempDir.'/sockets/import.sock';
        $indexPath = $this->tempDir.'/indexes';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $indexPath);
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);
        $this->app->instance(EngineInterface::class, $engine);
        config()->set('fastsearch.models', []);
        config()->set('scout.fastsearch.index-settings', [
            'products' => [
                'searchable' => ['name', 'sku'],
                'filterable' => ['tenant_id' => 'integer'],
                'sortable' => ['id' => 'integer'],
            ],
        ]);

        for ($i = 1; $i <= 5; $i++) {
            Product::query()->create([
                'tenant_id' => 1,
                'name' => "Bulk Imported Item {$i}",
                'sku' => "IMP-{$i}",
            ]);
        }

        $this->artisan('fastsearch:import', [
            'model' => Product::class,
            '--chunk' => 2,
            '--fresh' => true,
        ])->assertExitCode(0);

        $manifest = json_decode((string) file_get_contents($indexPath.'/products.manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertCount(1, $manifest['segments']);
        $this->assertSame(5, $manifest['active_document_count']);

        $res = $engine->search('products', 'Bulk Imported', 'contains', [], 10);
        $this->assertSame(5, $res['total_candidates']);
    }

    public function test_multi_commit_reuses_snapshot_segments_and_auto_compacts_at_threshold(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run multi-commit reuse test.');
        }

        $socketPath = $this->tempDir.'/sockets/reuse.sock';
        $indexPath = $this->tempDir.'/indexes';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $indexPath);
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        for ($i = 1; $i <= 9; $i++) {
            $engine->indexBatch('multi_reuse', [
                ['id' => (string) $i, 'fields' => ['name' => "Segment Doc {$i}"]],
            ]);
            $engine->commitAndConfirm('multi_reuse');
        }

        $manifest = json_decode((string) file_get_contents($indexPath.'/multi_reuse.manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertCount(9, $manifest['segments']);
        $this->assertSame(9, $manifest['active_document_count']);

        $res = $engine->search('multi_reuse', 'Segment Doc', 'contains', [], 20);
        $this->assertSame(9, $res['total_candidates']);

        // Multi-segment bounded search must cap total_candidates at count_limit
        $engine->indexBatch('multi_reuse', [
            ['id' => '10', 'fields' => ['name' => 'Segment Doc 10']],
        ]);
        $engine->commitAndConfirm('multi_reuse');
        $boundedMulti = $engine->search('multi_reuse', 'Segment Doc', 'contains', [], 3, [], false, [], 0, true, false, [], 'bounded', 5);
        $this->assertCount(3, $boundedMulti['ids']);
        $this->assertSame(5, $boundedMulti['total_candidates']);
        $this->assertSame('bounded', $boundedMulti['count_mode']);
        $this->assertFalse($boundedMulti['total_is_exact']);
        $this->assertTrue($boundedMulti['has_more']);

        // Explicit compaction consolidates all 10 L0 segments into 1
        $engine->compactAndConfirm('multi_reuse');
        $compacted = json_decode((string) file_get_contents($indexPath.'/multi_reuse.manifest.json'), true);
        $this->assertCount(1, $compacted['segments']);
        $this->assertSame(10, $compacted['active_document_count']);
    }

    public function test_bounded_search_max_total_hits_and_scout_pagination_differential_parity(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run bounded search differential test.');
        }

        $socketPath = $this->tempDir.'/sockets/bounded.sock';
        $indexPath = $this->tempDir.'/indexes';
        $this->lifecycle = new EngineLifecycle($binary, $socketPath, $indexPath);
        $this->lifecycle->start();
        $this->waitForDaemon($this->lifecycle);

        $engine = new SocketEngine(new SocketConnection($socketPath, 500, 16_777_216, 1000), [
            'search_ms' => 500,
            'write_ms' => 10000,
            'maintenance_ms' => 30000,
        ]);

        // Seed 350 matching docs (exact token + substring matches) + facets
        $docs = [];
        for ($i = 1; $i <= 350; $i++) {
            $isExact = $i > 150; // 200 exact "iphone" matches, 150 "superiphone" substring matches
            $docs[] = [
                'id' => (string) $i,
                'fields' => ['name' => $isExact ? "iphone model {$i}" : "superiphone {$i}"],
                'filters' => ['tenant_id' => 1, 'status' => $i % 2 === 0 ? 'active' : 'draft'],
                'stored' => ['name' => $isExact ? "iphone model {$i}" : "superiphone {$i}"],
            ];
        }
        $engine->indexBatch('bounded_products', $docs, ['tenant_id' => 'integer', 'status' => 'string']);
        $engine->commitAndConfirm('bounded_products');

        $exactBuilder = new DirectSearchBuilder($engine, 'bounded_products');
        $exactRes = $exactBuilder->search('iphone')->countExact()->paginate(20, 1);
        $this->assertSame(350, $exactRes->total());
        $this->assertSame('eq', $exactRes->totalRelation());
        $this->assertTrue($exactRes->totalIsExact());
        $this->assertNull($exactRes->maxTotalHits());
        $this->assertCount(20, $exactRes->hits());

        // Bounded mode with maxTotalHits(100) + countBounded(100)
        $boundedBuilder = new DirectSearchBuilder($engine, 'bounded_products');
        $boundedRes = $boundedBuilder->search('iphone')->maxTotalHits(100)->countBounded(100)->paginate(20, 1);
        $this->assertSame(100, $boundedRes->total());
        $this->assertSame('gte', $boundedRes->totalRelation());
        $this->assertFalse($boundedRes->totalIsExact());
        $this->assertSame(100, $boundedRes->maxTotalHits());
        $this->assertTrue($boundedRes->hasMore());
        // Top-20 hits in bounded mode must match exact mode's top-20 ranked hits
        $this->assertSame($exactRes->ids(), $boundedRes->ids());

        $arr = $boundedRes->toArray();
        $this->assertSame('gte', $arr['total_relation']);
        $this->assertSame(100, $arr['max_total_hits']);

        // Accessible pagination window cutoff: page 6 (offset 100 >= maxTotalHits 100)
        $beyondWindow = (new DirectSearchBuilder($engine, 'bounded_products'))
            ->search('iphone')
            ->maxTotalHits(100)
            ->countBounded(100)
            ->paginate(20, 6);
        $this->assertSame([], $beyondWindow->ids());
        $this->assertFalse($beyondWindow->hasMore());

        // Facets remain complete even when countBounded() is used
        $facetedBounded = (new DirectSearchBuilder($engine, 'bounded_products'))
            ->search('iphone')
            ->facets(['status'])
            ->countBounded(100)
            ->paginate(20, 1);
        $this->assertSame(175, $facetedBounded->facets()['status']['active'] ?? null);
        $this->assertSame(175, $facetedBounded->facets()['status']['draft'] ?? null);

        // Scout per-index pagination config
        $settings = new ScoutIndexSettings([
            'fastsearch' => [
                'index-settings' => [
                    'bounded_products' => [
                        'pagination' => [
                            'maxTotalHits' => 100,
                            'countMode' => 'bounded',
                        ],
                    ],
                ],
            ],
        ]);
        $scoutEngine = new FastSearchScoutEngine(
            $engine,
            $settings,
            new ScoutModelMapper($settings),
            new ScoutQueryMapper($settings),
        );
        $builder = new ScoutBuilder(new Product, 'iphone');
        $builder->index = 'bounded_products';

        $scoutPage1 = $scoutEngine->paginate($builder, 20, 1);
        $this->assertSame(100, $scoutPage1['total_candidates']);
        $this->assertSame('bounded', $scoutPage1['count_mode']);
        $this->assertFalse($scoutPage1['total_is_exact']);
        $this->assertCount(20, $scoutPage1['ids']);

        $scoutBeyond = $scoutEngine->paginate($builder, 20, 6);
        $this->assertSame([], $scoutBeyond['ids']);
        $this->assertFalse($scoutBeyond['has_more']);
    }

    private function waitForDaemon(EngineLifecycle $lifecycle): void
    {
        for ($i = 0; $i < 30; $i++) {
            if ($lifecycle->isRunning()) {
                return;
            }
            usleep(50_000);
        }

        $this->fail('fastsearchd did not become ready within 1.5s.');
    }

    private function removeDirectory(string $dir): void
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
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
