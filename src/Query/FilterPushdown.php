<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Query;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Extracts eligible top-level SQL WHERE predicates on configured filterable
 * columns and translates them into Blood native filter AST clauses (FS-056).
 *
 * SQL still retains all WHERE clauses, scopes, soft deletes, and tenant
 * constraints during model hydration; pushdown narrows the native candidate
 * set before max_candidate_ids truncation.
 */
final class FilterPushdown
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, string>  $filterableTypes
     * @return array<string, mixed>
     */
    public function extract(Builder $query, array $filterableTypes): array
    {
        if ($filterableTypes === []) {
            return [];
        }

        $table = $query->getModel()->getTable();
        $wheres = $query->getQuery()->wheres;
        if ($wheres === []) {
            return [];
        }

        $clauses = $this->extractFromWheres($wheres, $table, $filterableTypes);
        if ($clauses === []) {
            return [];
        }

        if (count($clauses) === 1) {
            return $clauses[0];
        }

        return [
            'op' => 'and',
            'clauses' => $clauses,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $wheres
     * @param  array<string, string>  $filterableTypes
     * @return array<int, array<string, mixed>>
     */
    private function extractFromWheres(array $wheres, string $table, array $filterableTypes): array
    {
        $clauses = [];

        foreach ($wheres as $where) {
            if (($where['boolean'] ?? 'and') !== 'and') {
                // An OR at the same level widens the outer query; do not narrow
                // native candidates with an AND-only subset when an OR sibling exists.
                return [];
            }

            $clause = $this->translateWhere($where, $table, $filterableTypes);
            if ($clause !== null) {
                $clauses[] = $clause;
            }
        }

        return $clauses;
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $filterableTypes
     * @return array<string, mixed>|null
     */
    private function translateWhere(array $where, string $table, array $filterableTypes): ?array
    {
        $type = $where['type'] ?? '';

        if ($type === 'Nested' && isset($where['query']) && is_object($where['query']) && property_exists($where['query'], 'wheres')) {
            /** @var array<int, array<string, mixed>> $nestedWheres */
            $nestedWheres = $where['query']->wheres;
            $nested = $this->extractFromWheres($nestedWheres, $table, $filterableTypes);
            if ($nested === []) {
                return null;
            }

            return count($nested) === 1 ? $nested[0] : ['op' => 'and', 'clauses' => $nested];
        }

        $rawCol = $where['column'] ?? null;
        if (! is_string($rawCol)) {
            return null;
        }
        $col = $this->normalizeColumn($rawCol, $table);
        if (! isset($filterableTypes[$col])) {
            return null;
        }
        $fieldType = $filterableTypes[$col];

        if ($type === 'Null') {
            return ['field' => $col, 'op' => 'is_null'];
        }
        if ($type === 'NotNull') {
            return ['field' => $col, 'op' => 'is_not_null'];
        }
        if ($type === 'In' && ! ($where['not'] ?? false) && is_array($where['values'] ?? null)) {
            $values = [];
            foreach ($where['values'] as $v) {
                $coerced = $this->coerceScalar($v, $fieldType);
                if ($coerced === null) {
                    return null;
                }
                $values[] = $coerced;
            }

            return ['field' => $col, 'op' => 'in', 'values' => $values];
        }
        if ($type === 'between' && ! ($where['not'] ?? false) && is_array($where['values'] ?? null) && count($where['values']) === 2) {
            if (! in_array($fieldType, ['integer', 'float', 'datetime'], true)) {
                return null;
            }
            $min = $this->coerceNumeric($where['values'][0], $fieldType);
            $max = $this->coerceNumeric($where['values'][1], $fieldType);
            if ($min === null || $max === null) {
                return null;
            }

            return ['field' => $col, 'op' => 'range', 'min' => $min, 'max' => $max];
        }
        if ($type === 'Basic') {
            $op = (string) ($where['operator'] ?? '=');
            $val = $where['value'] ?? null;

            if ($op === '=') {
                if ($val === null) {
                    return ['field' => $col, 'op' => 'is_null'];
                }
                $coerced = $this->coerceScalar($val, $fieldType);

                return $coerced !== null ? ['field' => $col, 'op' => 'eq', 'value' => $coerced] : null;
            }

            if (! in_array($fieldType, ['integer', 'float', 'datetime'], true)) {
                return null;
            }
            $num = $this->coerceNumeric($val, $fieldType);
            if ($num === null) {
                return null;
            }

            if ($op === '>=') {
                return ['field' => $col, 'op' => 'range', 'min' => $num, 'max' => null];
            }
            if ($op === '<=') {
                return ['field' => $col, 'op' => 'range', 'min' => null, 'max' => $num];
            }
            if ($op === '>' && in_array($fieldType, ['integer', 'datetime'], true)) {
                return ['field' => $col, 'op' => 'range', 'min' => (int) $num + 1, 'max' => null];
            }
            if ($op === '<' && in_array($fieldType, ['integer', 'datetime'], true)) {
                return ['field' => $col, 'op' => 'range', 'min' => null, 'max' => (int) $num - 1];
            }
        }

        return null;
    }

    private function normalizeColumn(string $column, string $table): string
    {
        if (str_starts_with($column, $table.'.')) {
            return substr($column, strlen($table) + 1);
        }

        return $column;
    }

    private function coerceScalar(mixed $value, string $type): int|float|bool|string|null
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

    private function coerceNumeric(mixed $value, string $type): int|float|null
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'integer' => is_numeric($value) ? (int) $value : null,
            'float' => is_numeric($value) ? (float) $value : null,
            'datetime' => $this->coerceDatetime($value),
            default => null,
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
