<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests;

use DevRavik\FastSearch\FastSearchServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            FastSearchServiceProvider::class,
        ];
    }
}
