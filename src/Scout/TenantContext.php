<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Trusted application-level tenant context resolver for mandatory native tenant isolation (FS-178).
 */
final class TenantContext
{
    private static ?Closure $resolver = null;

    public static function resolveUsing(?callable $resolver): void
    {
        self::$resolver = $resolver !== null ? Closure::fromCallable($resolver) : null;
    }

    public static function reset(): void
    {
        self::$resolver = null;
    }

    public static function resolve(?Model $model = null): int|string|null
    {
        if (self::$resolver !== null) {
            $value = (self::$resolver)($model);

            return is_int($value) || (is_string($value) && $value !== '') ? $value : null;
        }

        if (function_exists('app') && app()->bound('fastsearch.tenant_id')) {
            $bound = app()->make('fastsearch.tenant_id');

            return is_int($bound) || (is_string($bound) && $bound !== '') ? $bound : null;
        }

        return null;
    }
}
