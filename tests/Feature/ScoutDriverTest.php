<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Concerns\FastSearchable;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Scout\FastSearchScoutEngine;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\IndexReconciler;
use DevRavik\FastSearch\Tests\Fixtures\FakeEngine;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\EngineManager;
use Laravel\Scout\ScoutServiceProvider;
use Laravel\Scout\Searchable;

final class ScoutDriverTest extends TestCase
{
    private FakeEngine $fakeEngine;

    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            ScoutServiceProvider::class,
        ]);
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('scout.driver', 'fastsearch');
        $app['config']->set('scout.queue', false);
        $app['config']->set('scout.fastsearch.index-settings.scout_products', [
            'filterableAttributes' => [
                'category_id' => 'integer',
                'status' => 'string',
                'price' => 'integer',
            ],
            'sortableAttributes' => [
                'price' => 'integer',
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeEngine = new FakeEngine;
        $this->app->instance(EngineInterface::class, $this->fakeEngine);

        Schema::create('scout_products', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name');
            $table->unsignedInteger('category_id');
            $table->string('status');
            $table->integer('price');
            $table->timestamps();
        });

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    public function test_engine_manager_resolves_fastsearch_scout_driver(): void
    {
        $manager = $this->app->make(EngineManager::class);
        $engine = $manager->engine('fastsearch');

        $this->assertInstanceOf(FastSearchScoutEngine::class, $engine);
    }

    public function test_scout_searchable_model_updates_searches_paginates_and_hydrates_in_order(): void
    {
        $p1 = ScoutProduct::query()->create(['name' => 'Apple iPhone 16 Pro', 'category_id' => 10, 'status' => 'active', 'price' => 1000]);
        $p2 = ScoutProduct::query()->create(['name' => 'Apple iPhone 15', 'category_id' => 10, 'status' => 'active', 'price' => 700]);
        ScoutProduct::query()->create(['name' => 'Samsung Galaxy S25', 'category_id' => 20, 'status' => 'active', 'price' => 900]);

        $this->assertArrayHasKey((string) $p1->id, $this->fakeEngine->indexes['scout_products'] ?? []);
        $this->assertArrayHasKey((string) $p2->id, $this->fakeEngine->indexes['scout_products'] ?? []);

        // Return ids in reverse order (p2 before p1) to verify Scout map() preserves native order
        $this->fakeEngine->forcedSearchIds = [(string) $p2->id, (string) $p1->id];

        $paginator = ScoutProduct::search('iphone')
            ->where('category_id', 10)
            ->orderBy('price', 'asc')
            ->paginate(2);

        $this->assertSame(2, $paginator->total());
        $this->assertSame([(int) $p2->id, (int) $p1->id], $paginator->pluck('id')->all());

        // Delete & flush
        $p2->unsearchable();
        $this->assertArrayNotHasKey((string) $p2->id, $this->fakeEngine->indexes['scout_products'] ?? []);

        ScoutProduct::removeAllFromSearch();
        $this->assertArrayNotHasKey('scout_products', $this->fakeEngine->indexes);
    }

    public function test_prevents_double_sync_when_fastsearchable_and_scout_searchable_are_both_used(): void
    {
        $this->app['config']->set('fastsearch.sync.driver', 'outbox');

        DualTraitProduct::query()->create([
            'name' => 'Dual Trait iPhone',
            'category_id' => 10,
            'status' => 'active',
            'price' => 800,
        ]);

        // Scout handled the update; FastSearchable outbox observer must NOT also enqueue a duplicate row
        $this->assertSame(0, DB::table(ChangeRepository::TABLE)->count());
    }

    public function test_scout_end_to_end_against_live_native_daemon(): void
    {
        $binary = getenv('FASTSEARCH_BINARY') ?: '';
        if ($binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to run live Scout daemon integration test.');
        }

        $tempDir = sys_get_temp_dir().'/fastsearch-scout-'.bin2hex(random_bytes(5));
        $socketPath = $tempDir.'/engine.sock';
        $indexPath = $tempDir.'/indexes';
        mkdir($indexPath, 0700, true);

        $proc = proc_open(
            [$binary, '--socket', $socketPath, '--index-path', $indexPath],
            [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        $deadline = microtime(true) + 5.0;
        while (! file_exists($socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }

        try {
            $this->app->instance(EngineInterface::class, new SocketEngine(new SocketConnection($socketPath, 5000)));
            $this->app->forgetInstance(FastSearchScoutEngine::class);

            ScoutProduct::query()->create(['name' => 'Apple iPhone 16 Pro', 'category_id' => 10, 'status' => 'active', 'price' => 1000]);
            ScoutProduct::query()->create(['name' => 'Apple iPhone 15', 'category_id' => 10, 'status' => 'active', 'price' => 700]);
            ScoutProduct::query()->create(['name' => 'Apple iPhone 14', 'category_id' => 20, 'status' => 'archived', 'price' => 500]);

            $page = ScoutProduct::search('iphone')
                ->where('category_id', 10)
                ->orderBy('price', 'asc')
                ->paginate(1);

            $this->assertSame(2, $page->total());
            $this->assertSame(['Apple iPhone 15'], $page->pluck('name')->all());
        } finally {
            try {
                (new SocketConnection($socketPath, 2000))->send(['op' => 'shutdown', 'payload' => []]);
            } catch (\Throwable) {
            }
            @proc_terminate($proc);
            @proc_close($proc);
        }
    }

    public function test_scout_bulk_import_defers_commits_until_completion(): void
    {
        $engine = $this->app->make(EngineInterface::class);
        $this->assertInstanceOf(FakeEngine::class, $engine);

        /** @var FastSearchScoutEngine $scoutEngine */
        $scoutEngine = $this->app->make(FastSearchScoutEngine::class);

        $p1 = ScoutProduct::query()->create(['name' => 'Bulk Alpha', 'category_id' => 1, 'status' => 'active', 'price' => 10]);
        $p2 = ScoutProduct::query()->create(['name' => 'Bulk Beta', 'category_id' => 1, 'status' => 'active', 'price' => 20]);
        $beforeGen = $engine->stats('scout_products')['generation'] ?? 0;

        $scoutEngine->withoutImmediateCommit(function () use ($scoutEngine, $p1, $p2): void {
            $scoutEngine->update(new Collection([$p1]));
            $scoutEngine->update(new Collection([$p2]));
        });

        $stats = $engine->stats('scout_products');
        $this->assertSame(2, $stats['active_docs']);
        $this->assertSame($beforeGen + 1, $stats['generation']);
    }

    public function test_cli_maintenance_and_reconcile_support_scout_only_models_and_raw_index_names(): void
    {
        $p1 = ScoutProduct::query()->create(['name' => 'Scout CLI One', 'category_id' => 1, 'status' => 'active', 'price' => 100]);
        ScoutProduct::query()->create(['name' => 'Scout CLI Two', 'category_id' => 1, 'status' => 'active', 'price' => 200]);

        // Reconcile Scout-only model via IndexReconciler (repair=true verifies ScoutModelMapper + ScoutIndexSettings wiring)
        /** @var IndexReconciler $reconciler */
        $reconciler = $this->app->make(IndexReconciler::class);
        $report = $reconciler->reconcile(ScoutProduct::class, true);
        $this->assertSame('scout_products', $report['index']);
        $this->assertSame(2, $report['database_records']);
        $this->assertSame(2, $report['indexed_records']);

        // Stats, compact, verify, drop by raw index name and Scout model class
        /** @var FastSearchManager $manager */
        $manager = $this->app->make(FastSearchManager::class);
        $this->assertSame(2, $manager->indexes()->stats('scout_products')['active_docs']);
        $this->assertSame(2, $manager->indexes()->stats(ScoutProduct::class)['active_docs']);
        $manager->indexes()->compact('scout_products');
        $manager->indexes()->verify('scout_products');
        $manager->indexes()->drop('scout_products');

        $this->assertSame(0, $manager->indexes()->stats('scout_products')['active_docs'] ?? 0);
        $this->assertNotNull($p1->id);
    }

    public function test_scout_model_mapper_respects_explicit_filterable_attributes_and_preserves_tenant_and_soft_delete(): void
    {
        $this->app['config']->set('scout.fastsearch.index-settings.scout_products', [
            'searchableAttributes' => [
                'name',
            ],
            'filterableAttributes' => [
                'category_id' => 'integer',
                'status' => 'string',
            ],
            'sortableAttributes' => [
                'price' => 'integer',
            ],
            'storedAttributes' => [
                'name',
                'price',
            ],
        ]);

        $mapper = $this->app->make(ScoutModelMapper::class);
        $model = new ScoutProduct([
            'name' => 'Apple iPhone 16 Pro',
            'category_id' => 10,
            'status' => 'active',
            'price' => 999,
        ]);
        $model->id = 42;
        $model->setAttribute('tenant_id', 7);

        $doc = $mapper->map($model, 'scout_products');

        $this->assertSame(['name' => 'Apple iPhone 16 Pro'], $doc['fields']);
        $this->assertSame(['name' => 'Apple iPhone 16 Pro', 'price' => 999], $doc['stored'] ?? []);
        $this->assertArrayHasKey('category_id', $doc['filters'] ?? []);
        $this->assertArrayHasKey('status', $doc['filters'] ?? []);
        $this->assertArrayHasKey('tenant_id', $doc['filters'] ?? []);
        $this->assertArrayNotHasKey('name', $doc['filters'] ?? []);
        $this->assertArrayNotHasKey('price', $doc['filters'] ?? []);

        $inferred = $mapper->inferBatchFilterSchema($model, 'scout_products', [$doc]);
        $this->assertSame(['category_id', 'status', 'tenant_id'], array_keys($inferred));
    }
}

final class ScoutProduct extends Model
{
    use Searchable;

    protected $table = 'scout_products';

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category_id' => (int) $this->category_id,
            'status' => $this->status,
            'price' => (int) $this->price,
        ];
    }
}

final class DualTraitProduct extends Model
{
    use FastSearchable;
    use Searchable;

    protected $table = 'scout_products';

    protected $guarded = [];

    /**
     * @return array<string, mixed>
     */
    public function fastSearchConfiguration(): array
    {
        return ['searchable' => ['name']];
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name];
    }
}
