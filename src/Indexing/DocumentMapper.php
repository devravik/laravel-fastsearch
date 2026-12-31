<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Indexing;

use Illuminate\Database\Eloquent\Model;

/**
 * Maps an Eloquent model strictly to its configured searchable columns.
 * Non-searchable columns are never sent to the native engine.
 */
final class DocumentMapper
{
    private ModelRegistry $registry;

    public function __construct(ModelRegistry $registry)
    {
        $this->registry = $registry;
    }

    /**
     * @return array{id: string, fields: array<string, string>}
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

        return [
            'id' => is_scalar($key) ? (string) $key : '',
            'fields' => $fields,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function selectableColumns(Model $model): array
    {
        $config = $this->registry->configurationFor($model);
        $columns = array_merge([$model->getKeyName()], $config['searchable']);

        return array_values(array_unique($columns));
    }
}
