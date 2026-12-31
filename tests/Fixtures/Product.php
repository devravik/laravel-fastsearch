<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Fixtures;

use DevRavik\FastSearch\Concerns\FastSearchable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class Product extends Model
{
    use FastSearchable;
    use SoftDeletes;

    protected $table = 'products';

    protected $guarded = [];

    /**
     * @return array{searchable: array<int, string>, filterable: array<int, string>, sortable: array<int, string>}
     */
    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => ['name', 'description', 'sku'],
            'filterable' => ['tenant_id', 'status', 'category_id'],
            'sortable' => ['price', 'created_at'],
        ];
    }
}
