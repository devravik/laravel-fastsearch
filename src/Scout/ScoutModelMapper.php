<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Converts Scout Searchable Eloquent models (via toSearchableArray()) into
 * Blood engine batch documents with fields, typed filters, sorts, and stored data.
 */
final readonly class ScoutModelMapper
{
    public function __construct(
        private ScoutIndexSettings $settings,
    ) {}

    /**
     * @return array{id: string, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>, sorts?: array<string, int|float|bool|string|null>, stored?: array<string, mixed>}
     */
    public function map(Model $model, string $indexName): array
    {
        /** @var array<string, mixed> $array */
        $array = method_exists($model, 'toSearchableArray')
            ? $model->toSearchableArray()
            : $model->toArray();

        $key = method_exists($model, 'getScoutKey')
            ? $model->getScoutKey()
            : $model->getKey();

        $schema = $this->settings->schemaFor($model, $indexName);
        $fields = [];
        $filters = [];
        $sorts = [];

        $hasExplicitFilterSchema = $schema['filter_schema'] !== [];
        $searchableLookup = $schema['searchable'] !== [] ? array_flip($schema['searchable']) : null;
        foreach ($array as $col => $val) {
            $colName = (string) $col;
            if ($searchableLookup === null || isset($searchableLookup[$colName])) {
                $fields[$colName] = $this->toSearchableString($val);
            }

            $filterType = $schema['filter_schema'][$colName] ?? $this->inferType($val);
            if (isset($schema['filter_schema'][$colName]) || (! $hasExplicitFilterSchema && $this->isScalarFilterable($val))) {
                $filters[$colName] = $this->coerceTyped($val, $filterType);
            }

            if (isset($schema['sort_schema'][$colName])) {
                $sorts[$colName] = $this->coerceTyped($val, $schema['sort_schema'][$colName]);
            }
        }

        // Ensure soft-delete __soft_deleted attribute if present in Scout array or model
        if (isset($array['__soft_deleted'])) {
            $filters['__soft_deleted'] = (int) $array['__soft_deleted'];
        }

        // Ensure tenant_column is indexed if present on the model
        $tenantCfg = $this->settings->tenantConfigFor($model, $indexName);
        $tenantCol = $tenantCfg['tenant_column'];
        if (! array_key_exists($tenantCol, $filters)) {
            $tenantAttr = $model->getAttribute($tenantCol);
            if (is_int($tenantAttr) || is_string($tenantAttr)) {
                $tenantType = $schema['filter_schema'][$tenantCol] ?? $this->inferType($tenantAttr);
                $filters[$tenantCol] = $this->coerceTyped($tenantAttr, $tenantType);
            }
        }

        $doc = [
            'id' => is_scalar($key) ? (string) $key : '',
            'fields' => $fields,
        ];

        if ($filters !== []) {
            $doc['filters'] = $filters;
        }
        if ($sorts !== []) {
            $doc['sorts'] = $sorts;
        }
        if ($schema['stored'] !== []) {
            $stored = [];
            foreach ($schema['stored'] as $col) {
                if (array_key_exists($col, $array)) {
                    $stored[$col] = $array[$col];
                }
            }
            if ($stored !== []) {
                $doc['stored'] = $stored;
            }
        }

        return $doc;
    }

    /**
     * @param  array<int, array{id: string, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>}>  $documents
     * @return array<string, string>
     */
    public function inferBatchFilterSchema(Model $model, string $indexName, array $documents): array
    {
        $schema = $this->settings->schemaFor($model, $indexName)['filter_schema'];
        $hasExplicitSchema = $schema !== [];
        $tenantCol = $this->settings->tenantConfigFor($model, $indexName)['tenant_column'];

        foreach ($documents as $doc) {
            foreach ($doc['filters'] ?? [] as $col => $val) {
                if (! isset($schema[$col]) && (! $hasExplicitSchema || $col === '__soft_deleted' || $col === $tenantCol)) {
                    $schema[$col] = $this->inferType($val);
                }
            }
        }

        return $schema;
    }

    private function toSearchableString(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_scalar($val)) {
            return (string) $val;
        }
        if (is_array($val)) {
            return implode(' ', array_map(fn ($v): string => $this->toSearchableString($v), $val));
        }
        if (is_object($val) && method_exists($val, '__toString')) {
            return (string) $val;
        }

        return '';
    }

    private function isScalarFilterable(mixed $val): bool
    {
        return $val === null || is_scalar($val) || $val instanceof DateTimeInterface;
    }

    private function inferType(mixed $val): string
    {
        if (is_bool($val)) {
            return 'boolean';
        }
        if (is_int($val) || $val instanceof DateTimeInterface) {
            return 'integer';
        }
        if (is_float($val)) {
            return 'float';
        }
        if (is_string($val) && preg_match('/^-?\d+\.\d+$/', $val) === 1) {
            return 'float';
        }

        return 'string';
    }

    private function coerceTyped(mixed $val, string $type): int|float|bool|string|null
    {
        if ($val === null) {
            return null;
        }

        return match ($type) {
            'integer' => is_numeric($val) || is_bool($val) ? (int) $val : null,
            'float' => is_numeric($val) ? (float) $val : null,
            'boolean' => (bool) $val,
            'datetime' => $val instanceof DateTimeInterface
                ? $val->getTimestamp()
                : (is_int($val) ? $val : (is_string($val) && strtotime($val) !== false ? (int) strtotime($val) : null)),
            default => $this->toSearchableString($val),
        };
    }
}
