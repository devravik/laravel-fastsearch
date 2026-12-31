<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Feature;

use DevRavik\FastSearch\FastSearchServiceProvider;
use DevRavik\FastSearch\Tests\TestCase;

final class ServiceProviderTest extends TestCase
{
    public function test_service_provider_is_loaded(): void
    {
        $this->assertTrue($this->app->providerIsLoaded(FastSearchServiceProvider::class));
    }
}
