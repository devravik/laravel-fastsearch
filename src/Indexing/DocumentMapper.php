<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps an Eloquent model strictly to its configured searchable and filterable
 * columns. Unconfigured columns are never sent to the native engine.
 */
final readonly class DocumentMapper
{
    public function __construct(
        private ModelRegistry $registry
    ) {}

    /**
     * @return array{id: string, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>, sorts?: array<string, int|float|bool|string|null>, stored?: array<string, mixed>}
     */
    public function map(Model $model): array
    {
        $config = $this->registry->configurationFor($model);
        $fields = [];

        foreach ($config['searchable'] as $column) {
            $value = $model->getAttribute($column);
            if ($value === null) {
                $fields[$column] = '';
            } elseif (is_bool($value)) {
                $fields[$column] = $value ? '1' : '0';
            } elseif (is_scalar($value)) {
                $fields[$column] = (string) $value;
            } elseif (is_object($value) && method_exists($value, '__toString')) {
                $fields[$column] = (string) $value;
            } else {
                $fields[$column] = '';
            }
        }

        $key = $model->getKey();
        $doc = [
            'id' => is_scalar($key) ? (string) $key : '',
            'fields' => $fields,
        ];

        $filterableTypes = $config['filterable_types'];
        if ($filterableTypes !== []) {
            $filters = [];
            foreach ($filterableTypes as $column => $type) {
                $filters[$column] = $this->coerceFilterValue($model->getAttribute($column), $type);
            }
            $doc['filters'] = $filters;
        }

        $sortableTypes = $config['sortable_types'];
        if ($sortableTypes !== []) {
            $sorts = [];
            foreach ($sortableTypes as $column => $type) {
                $sorts[$column] = $this->coerceFilterValue($model->getAttribute($column), $type);
            }
            $doc['sorts'] = $sorts;
        }

        $storedColumns = $config['stored'];
        if ($storedColumns !== []) {
            $stored = [];
            foreach ($storedColumns as $column) {
                $val = $model->getAttribute($column);
                $stored[$column] = $val instanceof DateTimeInterface ? $val->format(DateTimeInterface::ATOM) : $val;
            }
            $doc['stored'] = $stored;
        }

        return $doc;
    }

    /**
     * @return array<string, string>
     */
    public function filterSchema(Model $model): array
    {
        return $this->registry->configurationFor($model)['filterable_types'];
    }

    /**
     * @return array<string, string>
     */
    public function sortSchema(Model $model): array
    {
        return $this->registry->configurationFor($model)['sortable_types'];
    }

    /**
     * @return array<int, string>
     */
    public function selectableColumns(Model $model): array
    {
        $config = $this->registry->configurationFor($model);
        $columns = array_merge([$model->getKeyName()], $config['searchable'], $config['filterable'], $config['sortable'], $config['stored']);

        return array_values(array_unique($columns));
    }

    private function coerceFilterValue(mixed $value, string $type): int|float|bool|string|null
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'integer' => is_numeric($value) || is_bool($value) ? (int) $value : null,
            'float' => is_numeric($value) ? (float) $value : null,
            'boolean' => (bool) $value,
            'datetime' => $this->coerceDatetime($value),
            default => is_scalar($value) || (is_object($value) && method_exists($value, '__toString'))
                ? (string) $value
                : null,
        };
    }

    private function coerceDatetime(mixed $value): ?int
    {
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $ts = strtotime($value);

            return $ts !== false ? $ts : null;
        }

        return null;
    }
}
