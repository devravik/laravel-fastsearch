<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Query\QueryPlanner;
use DevRavik\FastSearch\Query\SearchBuilder;
use PHPUnit\Framework\TestCase;

final class QueryPlannerTest extends TestCase
{
    public function test_plans_native_by_default_when_all_conditions_satisfied(): void
    {
        $planner = new QueryPlanner([
            'enabled' => true,
            'max_query_length' => 256,
            'max_index_lag_seconds' => 5,
        ]);

        $plan = $planner->plan('iphone', 'contains', ['name'], true, 0, 1.2);
        $this->assertSame(QueryPlanner::STRATEGY_NATIVE, $plan['strategy']);
        $this->assertSame(QueryPlanner::POLICY_NATIVE, $plan['policy']);
        $this->assertFalse($plan['verify_sql']);
        $this->assertNull($plan['reason']);
    }

    public function test_verified_policy_enables_sql_verification(): void
    {
        $planner = new QueryPlanner([
            'enabled' => true,
            'search' => ['policy' => QueryPlanner::POLICY_VERIFIED],
        ]);

        $plan = $planner->plan('iphone', 'contains', ['name'], true);
        $this->assertSame(QueryPlanner::STRATEGY_NATIVE, $plan['strategy']);
        $this->assertSame(QueryPlanner::POLICY_VERIFIED, $plan['policy']);
        $this->assertTrue($plan['verify_sql']);
    }

    public function test_native_policy_rejects_disabled_unsupported_stale_and_transaction_without_fallback(): void
    {
        $disabled = new QueryPlanner(['enabled' => false]);
        try {
            $disabled->plan('iphone', 'contains', ['name'], true);
            $this->fail('Expected FastSearchException when disabled under native policy.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('disabled', $e->getMessage());
        }

        $planner = new QueryPlanner([
            'enabled' => true,
            'max_query_length' => 10,
            'max_index_lag_seconds' => 5,
        ]);

        $unavailablePlan = $planner->plan('iphone', 'contains', ['name'], false);
        $this->assertSame('engine_unavailable', $unavailablePlan['reason']);
        $this->assertFalse($planner->allowsFallbackFor('unavailable'));

        try {
            $planner->plan('iphone', 'fuzzy', ['name'], true);
            $this->fail('Expected FastSearchException for unsupported mode under native policy.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('Unsupported search mode', $e->getMessage());
        }

        try {
            $planner->plan('iphone', 'contains', ['name'], true, 1);
            $this->fail('Expected FastSearchException for active transaction without fallback.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        }

        try {
            $planner->plan('iphone', 'contains', ['name'], true, 0, 12.5);
            $this->fail('Expected FastSearchException for stale index without fallback.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('lag', $e->getMessage());
        }
    }

    public function test_fallback_policy_returns_sql_fallback_with_explicit_reasons(): void
    {
        $disabled = new QueryPlanner([
            'enabled' => false,
            'search' => ['policy' => QueryPlanner::POLICY_FALLBACK],
        ]);
        $this->assertSame('disabled', $disabled->plan('iphone', 'contains', ['name'], true)['reason']);

        $planner = new QueryPlanner([
            'enabled' => true,
            'max_query_length' => 10,
            'max_index_lag_seconds' => 5,
            'search' => ['policy' => QueryPlanner::POLICY_FALLBACK],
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
