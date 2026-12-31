<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Query\QueryPlanner;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Tests\Fixtures\FakeEngine;
use DevRavik\FastSearch\Tests\Fixtures\Product;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EloquentSearchTest extends TestCase
{
    private FakeEngine $fakeEngine;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('fastsearch.models', [Product::class]);
        $app['config']->set('fastsearch.sync.driver', 'manual');
        $app['config']->set('fastsearch.max_index_lag_seconds', 5);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeEngine = new FakeEngine;
        $this->app->instance(EngineInterface::class, $this->fakeEngine);

        Schema::create('products', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tenant_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('sku');
            $table->string('status')->default('active');
            $table->unsignedInteger('category_id')->default(1);
            $table->integer('price')->default(0);
            $table->string('secret_token')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->seedProducts();
        $this->app->make(FastSearchManager::class)->indexes()->build(Product::class);
    }

    private function seedProducts(): void
    {
        Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Apple iPhone 16 Pro',
            'description' => '50% brighter display',
            'sku' => 'APL-IP16',
            'status' => 'active',
            'category_id' => 10,
            'price' => 1000,
            'secret_token' => 'top-secret-1',
        ]);
        Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Samsung Galaxy S25',
            'description' => 'Android smartphone foo_bar',
            'sku' => 'SAM-S25',
            'status' => 'active',
            'category_id' => 10,
            'price' => 900,
            'secret_token' => 'top-secret-2',
        ]);
        Product::query()->create([
            'tenant_id' => 2,
            'name' => 'Apple iPhone 16 Tenant 2',
            'description' => 'Isolated tenant record',
            'sku' => 'APL-T2',
            'status' => 'active',
            'category_id' => 10,
            'price' => 1100,
            'secret_token' => 'top-secret-3',
        ]);
        $trashed = Product::query()->create([
            'tenant_id' => 1,
            'name' => 'Apple iPhone 14 Deleted',
            'description' => 'Soft deleted model',
            'sku' => 'APL-IP14',
            'status' => 'active',
            'category_id' => 10,
            'price' => 600,
            'secret_token' => 'top-secret-4',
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
            'secret_token' => 'top-secret-5',
        ]);
    }

    public function test_index_builder_never_sends_non_searchable_columns(): void
    {
        $doc = $this->fakeEngine->indexes['products']['1'] ?? [];
        $this->assertArrayHasKey('name', $doc);
        $this->assertArrayHasKey('description', $doc);
        $this->assertArrayHasKey('sku', $doc);
        $this->assertArrayNotHasKey('secret_token', $doc);
        $this->assertArrayNotHasKey('tenant_id', $doc);
        $this->assertSame(1, $this->fakeEngine->commitCount);
    }

    public function test_native_acceleration_preserves_tenant_isolation_soft_deletes_and_pagination(): void
    {
        // Even if the native engine returns cross-tenant and soft-deleted IDs, SQL enforces authority.
        $this->fakeEngine->forcedSearchIds = ['1', '2', '3', '4'];

        $page = Product::query()
            ->where('tenant_id', 1)
            ->fastSearch('iphone')
            ->orderBy('id')
            ->paginate(1);

        $manager = $this->app->make(FastSearchManager::class);
        $resolution = $manager->lastResolution();

        $this->assertSame(QueryPlanner::STRATEGY_NATIVE, $resolution['strategy'] ?? null);
        $this->assertSame(1, $page->total());
        $this->assertSame(['Apple iPhone 16 Pro'], $page->pluck('name')->all());
    }

    public function test_native_false_positives_and_empty_ids_are_handled_exactly(): void
    {
        $this->fakeEngine->forcedSearchIds = ['1', '2', '5'];
        $hits = Product::query()->fastSearch('samsung')->pluck('sku')->all();
        $this->assertSame(['SAM-S25'], $hits);

        $this->fakeEngine->forcedSearchIds = [];
        $empty = Product::query()->fastSearch('samsung')->get();
        $this->assertCount(0, $empty);
    }

    public function test_escapes_sql_wildcards_for_literal_substring_search(): void
    {
        $this->assertSame(['APL-IP16'], Product::query()->fastSearch('50%')->pluck('sku')->all());
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('foo_bar')->pluck('sku')->all());
    }

    public function test_supports_exact_prefix_tokens_and_column_filtering(): void
    {
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('SAM-S25', ['sku'], 'exact')->pluck('sku')->all());
        $this->assertSame(['SAM-S25'], Product::query()->fastSearch('sam gal', ['name'], 'prefix')->pluck('sku')->all());
        $this->assertSame(['APL-IP16', 'APL-T2'], Product::query()->fastSearch('16 apple', ['name'], 'tokens')->orderBy('id')->pluck('sku')->all());
        $this->assertSame(['MUG-01'], Product::query()->fastSearch('Café', ['name'])->pluck('sku')->all());
    }

    public function test_falls_back_to_sql_when_engine_unavailable_or_truncated_or_in_transaction(): void
    {
        $manager = $this->app->make(FastSearchManager::class);

        // 1. Engine unavailable
        $this->fakeEngine->available = false;
        $rows = Product::query()->where('tenant_id', 1)->fastSearch('iphone')->pluck('sku')->all();
        $this->assertSame(['APL-IP16'], $rows);
        $this->assertSame(QueryPlanner::STRATEGY_SQL_FALLBACK, $manager->lastResolution()['strategy'] ?? null);
        $this->assertSame('engine_unavailable', $manager->lastResolution()['reason'] ?? null);

        // 2. Candidate limit exceeded (truncated)
        $this->fakeEngine->available = true;
        $this->fakeEngine->simulateTruncated = true;
        $rows = Product::query()->where('tenant_id', 1)->fastSearch('iphone')->pluck('sku')->all();
        $this->assertSame(['APL-IP16'], $rows);
        $this->assertSame(QueryPlanner::STRATEGY_SQL_FALLBACK, $manager->lastResolution()['strategy'] ?? null);
        $this->assertSame('candidate_limit_exceeded', $manager->lastResolution()['reason'] ?? null);

        // 3. Active DB transaction
        $this->fakeEngine->simulateTruncated = false;
        DB::transaction(function () use ($manager): void {
            $rows = Product::query()->where('tenant_id', 1)->fastSearch('iphone')->pluck('sku')->all();
            $this->assertSame(['APL-IP16'], $rows);
            $this->assertSame(QueryPlanner::STRATEGY_SQL_FALLBACK, $manager->lastResolution()['strategy'] ?? null);
            $this->assertSame('active_transaction', $manager->lastResolution()['reason'] ?? null);
        });
    }

    public function test_falls_back_when_outbox_index_lag_exceeds_threshold(): void
    {
        $this->app['config']->set('fastsearch.sync.driver', 'outbox');
        // Rebuild manager singleton so it picks up updated config
        $this->app->forgetInstance(FastSearchManager::class);

        DB::table(ChangeRepository::TABLE)->insert([
            'index_name' => 'products',
            'record_id' => '1',
            'operation' => ChangeRepository::OP_UPSERT,
            'attempts' => 0,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 30),
        ]);

        $manager = $this->app->make(FastSearchManager::class);
        $rows = Product::query()->where('tenant_id', 1)->fastSearch('iphone')->pluck('sku')->all();
        $this->assertSame(['APL-IP16'], $rows);
        $this->assertSame('stale_index', $manager->lastResolution()['reason'] ?? null);
    }

    public function test_grouped_or_clauses_never_break_outer_query_semantics(): void
    {
        $rows = Product::query()
            ->where('tenant_id', 1)
            ->where('status', 'active')
            ->fastSearch('galaxy')
            ->pluck('sku')
            ->all();

        $this->assertSame(['SAM-S25'], $rows);

        $none = Product::query()
            ->where('tenant_id', 1)
            ->where('status', 'active')
            ->fastSearch('Café')
            ->pluck('sku')
            ->all();

        $this->assertSame([], $none);
    }

    public function test_rejects_searching_non_configured_sensitive_columns(): void
    {
        $this->expectException(FastSearchException::class);
        $this->expectExceptionMessage('not configured as searchable');
        Product::query()->fastSearch('top-secret', ['secret_token'])->get();
    }
}
