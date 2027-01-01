<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use Illuminate\Database\Eloquent\Model;

final class ModelRegistry
{
    /** @var array<string, class-string<Model>> */
    private array $byIndex = [];

    /** @var array<class-string<Model>, string> */
    private array $byClass = [];

    /**
     * @param  array<int, string>  $models
     */
    public function __construct(array $models = [])
    {
        foreach ($models as $modelClass) {
            $this->register($modelClass);
        }
    }

    public function register(string $modelClass): void
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new FastSearchException('Registered FastSearch model must extend Eloquent Model: '.$modelClass);
        }

        if (! method_exists($modelClass, 'fastSearchConfiguration')) {
            throw new FastSearchException('Model must implement fastSearchConfiguration(): '.$modelClass);
        }

        $instance = new $modelClass;
        $indexName = $this->resolveIndexName($instance);
        ProtocolFrame::validateIndexName($indexName);

        $this->byIndex[$indexName] = $modelClass;
        $this->byClass[$modelClass] = $indexName;
    }

    public function indexNameFor(string $modelOrIndex): string
    {
        if (isset($this->byIndex[$modelOrIndex])) {
            return $modelOrIndex;
        }

        if (isset($this->byClass[$modelOrIndex])) {
            return $this->byClass[$modelOrIndex];
        }

        if (class_exists($modelOrIndex) && is_subclass_of($modelOrIndex, Model::class)) {
            $this->register($modelOrIndex);

            return $this->byClass[$modelOrIndex];
        }

        throw new FastSearchException('Unknown FastSearch model or index: '.$modelOrIndex);
    }

    /**
     * @return class-string<Model>
     */
    public function modelClassFor(string $modelOrIndex): string
    {
        $index = $this->indexNameFor($modelOrIndex);

        return $this->byIndex[$index];
    }

    /**
     * @return array<string, class-string<Model>>
     */
    public function all(): array
    {
        return $this->byIndex;
    }

    public function resolveIndexName(Model $model): string
    {
        if (method_exists($model, 'fastSearchIndexName')) {
            $name = $model->fastSearchIndexName();
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        $table = strtolower($model->getTable());
        $normalized = preg_replace('/[^a-z0-9_-]+/', '_', $table);

        return trim(is_string($normalized) ? $normalized : $table, '_-');
    }

    public const SUPPORTED_FILTER_TYPES = ['string', 'integer', 'float', 'boolean', 'datetime'];

    /**
     * @return array{searchable: array<int, string>, filterable: array<int, string>, filterable_types: array<string, string>, sortable: array<int, string>, sortable_types: array<string, string>, stored: array<int, string>}
     */
    public function configurationFor(Model $model): array
    {
        /** @var array<string, mixed> $config */
        $config = method_exists($model, 'fastSearchConfiguration')
            ? $model->fastSearchConfiguration()
            : [];

        $filterableTypes = $this->normalizeTypedColumns($config['filterable'] ?? []);
        $sortableTypes = $this->normalizeTypedColumns($config['sortable'] ?? [], $filterableTypes);

        return [
            'searchable' => $this->normalizeColumns($config['searchable'] ?? []),
            'filterable' => array_keys($filterableTypes),
            'filterable_types' => $filterableTypes,
            'sortable' => array_keys($sortableTypes),
            'sortable_types' => $sortableTypes,
            'stored' => $this->normalizeColumns($config['stored'] ?? []),
        ];
    }

    /**
     * @param  mixed  $columns
     * @param  array<string, string>  $fallbackTypes
     * @return array<string, string>
     */
    private function normalizeTypedColumns($columns, array $fallbackTypes = []): array
    {
        if (! is_array($columns)) {
            return [];
        }

        $out = [];
        foreach ($columns as $key => $val) {
            if (is_int($key) && is_string($val)) {
                $col = trim($val);
                if ($col !== '') {
                    $out[$col] = $fallbackTypes[$col] ?? 'string';
                }
            } elseif (is_string($key) && is_string($val)) {
                $col = trim($key);
                $type = strtolower(trim($val));
                if ($col !== '') {
                    if (! in_array($type, self::SUPPORTED_FILTER_TYPES, true)) {
                        throw new FastSearchException("Unsupported filterable field type '{$type}' for column '{$col}'.");
                    }
                    $out[$col] = $type;
                }
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $columns
     * @return array<int, string>
     */
    private function normalizeColumns($columns): array
    {
        if (! is_array($columns)) {
            return [];
        }

        $result = [];
        foreach ($columns as $col) {
            if (is_string($col) && $col !== '') {
                $result[] = $col;
            }
        }

        return array_values(array_unique($result));
    }
}
