<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Builder;

/**
 * Translates Laravel Scout Builder constraints ($wheres, $whereIns, $orders,
 * $options) into Blood native search parameters.
 */
final class ScoutQueryMapper
{
    /**
     * @param  Builder<Model>  $builder
     * @return array{
     *     query: string,
     *     mode: string,
     *     fields: array<int, string>,
     *     filters: array<string, mixed>,
     *     sort: array<int, array{field: string, direction: string}>,
     *     limit: int
     * }
     */
    public function map(Builder $builder, ?int $overrideLimit = null): array
    {
        $clauses = [];

        foreach ($builder->wheres as $key => $value) {
            if (is_array($value) && isset($value['field'])) {
                $clause = $this->mapStructuredWhere(
                    (string) $value['field'],
                    (string) ($value['operator'] ?? '='),
                    $value['value'] ?? null,
                );
                if ($clause !== null) {
                    $clauses[] = $clause;
                }
            } elseif (is_string($key)) {
                if ($value === null) {
                    $clauses[] = ['field' => $key, 'op' => 'is_null'];
                } else {
                    $clauses[] = ['field' => $key, 'op' => 'eq', 'value' => $value];
                }
            }
        }

        foreach ($builder->whereIns as $field => $values) {
            if (is_array($values)) {
                $clauses[] = ['field' => (string) $field, 'op' => 'in', 'values' => array_values($values)];
            }
        }

        $filters = [];
        if (count($clauses) === 1) {
            $filters = $clauses[0];
        } elseif (count($clauses) > 1) {
            $filters = ['op' => 'and', 'clauses' => $clauses];
        }

        $sort = [];
        foreach ($builder->orders as $order) {
            if (is_array($order) && is_string($order['column'] ?? null)) {
                $dir = strtolower((string) ($order['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
                $sort[] = ['field' => $order['column'], 'direction' => $dir];
            }
        }

        $mode = is_string($builder->options['mode'] ?? null) ? $builder->options['mode'] : 'contains';
        $fields = is_array($builder->options['fields'] ?? null)
            ? array_values(array_filter(array_map('strval', $builder->options['fields'])))
            : [];

        $limit = $overrideLimit ?? ($builder->limit ?? 5000);

        return [
            'query' => (string) $builder->query,
            'mode' => $mode,
            'fields' => $fields,
            'filters' => $filters,
            'sort' => $sort,
            'limit' => max(1, (int) $limit),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapStructuredWhere(string $field, string $operator, mixed $value): ?array
    {
        if ($operator === '=') {
            return $value === null
                ? ['field' => $field, 'op' => 'is_null']
                : ['field' => $field, 'op' => 'eq', 'value' => $value];
        }

        if ($operator === '>=' && (is_int($value) || is_float($value))) {
            return ['field' => $field, 'op' => 'range', 'min' => $value, 'max' => null];
        }
        if ($operator === '<=' && (is_int($value) || is_float($value))) {
            return ['field' => $field, 'op' => 'range', 'min' => null, 'max' => $value];
        }
        if ($operator === '>' && (is_int($value) || is_float($value))) {
            return ['field' => $field, 'op' => 'range', 'min' => is_int($value) ? $value + 1 : $value + 1e-9, 'max' => null];
        }
        if ($operator === '<' && (is_int($value) || is_float($value))) {
            return ['field' => $field, 'op' => 'range', 'min' => null, 'max' => is_int($value) ? $value - 1 : $value - 1e-9];
        }

        return null;
    }
}
