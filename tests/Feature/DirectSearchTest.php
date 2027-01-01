<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Facades\FastSearch;
use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Search\SearchHit;
use DevRavik\FastSearch\Search\SearchResult;
use DevRavik\FastSearch\Tests\Fixtures\FakeEngine;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class DirectSearchTest extends TestCase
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
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEngine = new FakeEngine;
        $this->app->instance(EngineInterface::class, $this->fakeEngine);
        FastSearch::clearAuthorizers();
    }

    public function test_direct_search_executes_zero_sql_queries_and_returns_search_result(): void
    {
        $this->fakeEngine->forcedSearchIds = ['10', '20'];

        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = FastSearch::index('products')
            ->search('iphone')
            ->where('category_id', 10)
            ->whereBetween('price', [20000, 100000])
            ->orderBy('price', 'asc')
            ->paginate(20);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries, 'Direct Index Search must execute zero SQL queries.');
        $this->assertInstanceOf(SearchResult::class, $result);
        $this->assertSame(['10', '20'], $result->ids());
        $this->assertSame(2, $result->total());
        $this->assertSame(20, $result->perPage());
        $this->assertSame(1, $result->currentPage());
        $this->assertSame(1, $result->lastPage());
        $this->assertInstanceOf(SearchHit::class, $result->hits()[0]);
        $this->assertInstanceOf(LengthAwarePaginator::class, $result->toPaginator());
    }

    public function test_direct_search_enforces_require_tenant_and_authorizer_callbacks(): void
    {
        $this->app['config']->set('fastsearch.direct_search.require_tenant', true);
        $this->app->forgetInstance(FastSearchManager::class);
        FastSearch::clearResolvedInstances();

        try {
            FastSearch::index('products')->search('iphone')->paginate(10);
            $this->fail('Expected FastSearchException when require_tenant is true and no tenant is provided.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('tenant', $e->getMessage());
        }

        // Explicit forTenant() satisfies require_tenant
        $this->fakeEngine->forcedSearchIds = ['1'];
        $res = FastSearch::index('products')->forTenant(42)->search('iphone')->paginate(10);
        $this->assertSame(['1'], $res->ids());

        // Registered authorizer returning null denies access
        FastSearch::authorizeIndex('products', static fn (string $idx): ?array => null);
        try {
            FastSearch::index('products')->search('iphone')->paginate(10);
            $this->fail('Expected FastSearchException when authorizer denies access.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('authorization denied', $e->getMessage());
        }
    }
}
