<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Query\QueryPlanner;
use DevRavik\FastSearch\Query\SearchBuilder;
use PHPUnit\Framework\TestCase;

final class QueryPlannerTest extends TestCase
{
    public function test_plans_native_when_all_conditions_satisfied(): void
    {
        $planner = new QueryPlanner([
            'enabled' => true,
            'max_query_length' => 256,
            'max_index_lag_seconds' => 5,
            'fallback' => [
                'on_active_transaction' => true,
                'on_stale_index' => true,
            ],
        ]);

        $plan = $planner->plan('iphone', 'contains', ['name'], true, 0, 1.2);
        $this->assertSame(QueryPlanner::STRATEGY_NATIVE, $plan['strategy']);
        $this->assertNull($plan['reason']);
    }

    public function test_returns_sql_fallback_with_explicit_reasons(): void
    {
        $disabled = new QueryPlanner(['enabled' => false]);
        $this->assertSame('disabled', $disabled->plan('iphone', 'contains', ['name'], true)['reason']);

        $planner = new QueryPlanner([
            'enabled' => true,
            'max_query_length' => 10,
            'max_index_lag_seconds' => 5,
        ]);

        $this->assertSame('no_searchable_columns', $planner->plan('iphone', 'contains', [], true)['reason']);
        $this->assertSame('empty_query', $planner->plan('   ', 'contains', ['name'], true)['reason']);
        $this->assertSame('query_too_long', $planner->plan('abcdefghijkl', 'contains', ['name'], true)['reason']);
        $this->assertSame('unsupported_mode', $planner->plan('iphone', 'fuzzy', ['name'], true)['reason']);
        $this->assertSame('active_transaction', $planner->plan('iphone', 'contains', ['name'], true, 1)['reason']);
        $this->assertSame('stale_index', $planner->plan('iphone', 'contains', ['name'], true, 0, 12.5)['reason']);
        $this->assertSame('engine_unavailable', $planner->plan('iphone', 'contains', ['name'], false)['reason']);
    }

    public function test_escapes_sql_like_wildcards(): void
    {
        $this->assertSame('50!% off!_now !! deal', SearchBuilder::escapeLike('50% off_now ! deal'));
        $this->assertSame('a\\b', SearchBuilder::escapeLike('a\\b'));
    }
}
