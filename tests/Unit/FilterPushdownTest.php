<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use DevRavik\FastSearch\Query\FilterPushdown;
use DevRavik\FastSearch\Tests\Fixtures\Product;
use DevRavik\FastSearch\Tests\TestCase;

final class FilterPushdownTest extends TestCase
{
    public function test_extracts_eligible_and_filters_and_ignores_unconfigured_columns(): void
    {
        $query = Product::query()
            ->where('category_id', 10)
            ->whereIn('status', ['active', 'featured'])
            ->whereBetween('price', [100, 500])
            ->whereNull('deleted_at')
            ->where('secret_token', 'abc');

        $pushdown = new FilterPushdown;
        $ast = $pushdown->extract($query, [
            'category_id' => 'integer',
            'status' => 'string',
            'price' => 'integer',
            'deleted_at' => 'datetime',
        ]);

        $this->assertSame('and', $ast['op'] ?? null);
        $clauses = $ast['clauses'] ?? [];
        $this->assertCount(4, $clauses);
        $this->assertSame(['field' => 'category_id', 'op' => 'eq', 'value' => 10], $clauses[0]);
        $this->assertSame(['field' => 'status', 'op' => 'in', 'values' => ['active', 'featured']], $clauses[1]);
        $this->assertSame(['field' => 'price', 'op' => 'range', 'min' => 100, 'max' => 500], $clauses[2]);
        $this->assertSame(['field' => 'deleted_at', 'op' => 'is_null'], $clauses[3]);
    }

    public function test_translates_strict_integer_inequalities_and_table_qualified_columns(): void
    {
        $query = Product::query()
            ->where('products.price', '>', 99)
            ->where('products.price', '<', 501);

        $ast = (new FilterPushdown)->extract($query, ['price' => 'integer']);

        $this->assertSame([
            'op' => 'and',
            'clauses' => [
                ['field' => 'price', 'op' => 'range', 'min' => 100, 'max' => null],
                ['field' => 'price', 'op' => 'range', 'min' => null, 'max' => 500],
            ],
        ], $ast);
    }

    public function test_skips_pushdown_when_top_level_or_clause_exists(): void
    {
        $query = Product::query()
            ->where('category_id', 10)
            ->orWhere('status', 'active');

        $ast = (new FilterPushdown)->extract($query, [
            'category_id' => 'integer',
            'status' => 'string',
        ]);

        $this->assertSame([], $ast);
    }
}
