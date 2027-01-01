<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Facades;

use DevRavik\FastSearch\FastSearchManager;
use DevRavik\FastSearch\Search\DirectSearchBuilder;
use Illuminate\Support\Facades\Facade;

/**
 * @method static DirectSearchBuilder index(string $index)
 * @method static void authorizeIndex(string $index, callable $resolver)
 * @method static void clearAuthorizers()
 *
 * @see FastSearchManager
 */
final class FastSearch extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return FastSearchManager::class;
    }
}
