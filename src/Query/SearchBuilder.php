<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Query;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Applies native candidate constraints and authoritative SQL verification
 * inside grouped WHERE closures so scopes, soft deletes, tenant predicates,
 * relationships, ordering, and pagination remain exact (ADR-004).
 */
final class SearchBuilder
{
    private const COLUMN_IDENTIFIER_PATTERN = '/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)?$/';

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $builder
     * @param  array<int, string>  $columns
     * @param  array{strategy: string, policy?: string, verify_sql?: bool, ids: array<int, string>, reason: ?string}  $resolution
     * @return Builder<TModel>
     */
    public function apply(
        Builder $builder,
        string $term,
        array $columns,
        string $mode,
        array $resolution
    ): Builder {
        $trimmed = trim($term);
        if ($trimmed === '' || $columns === []) {
            return $builder;
        }

        $model = $builder->getModel();
        $qualifiedColumns = [];
        foreach ($columns as $column) {
            $qualified = $model->qualifyColumn($column);
            if (preg_match(self::COLUMN_IDENTIFIER_PATTERN, $qualified) !== 1) {
                throw new FastSearchException('Invalid searchable column identifier.');
            }
            $qualifiedColumns[] = $qualified;
        }

        if ($resolution['strategy'] === QueryPlanner::STRATEGY_NATIVE) {
            $ids = $this->normalizeKeysForModel($model, $resolution['ids']);
            if ($ids === []) {
                return $builder->whereRaw('1 = 0');
            }

            $qualifiedKey = $model->getQualifiedKeyName();
            $verifySql = (bool) ($resolution['verify_sql'] ?? false);

            $applyKeys = static function (Builder $target) use ($qualifiedKey, $ids): void {
                if (count($ids) === 1) {
                    $target->where($qualifiedKey, '=', $ids[0]);
                } else {
                    $target->whereIn($qualifiedKey, $ids);
                }
            };

            if (! $verifySql) {
                $applyKeys($builder);

                return $builder;
            }

            return $builder->where(function (Builder $group) use ($applyKeys, $qualifiedColumns, $trimmed, $mode): void {
                $applyKeys($group);
                $group->where(function (Builder $verify) use ($qualifiedColumns, $trimmed, $mode): void {
                    $this->applySqlPredicate($verify, $qualifiedColumns, $trimmed, $mode);
                });
            });
        }

        return $builder->where(function (Builder $verify) use ($qualifiedColumns, $trimmed, $mode): void {
            $this->applySqlPredicate($verify, $qualifiedColumns, $trimmed, $mode);
        });
    }

    public static function escapeLike(string $value): string
    {
        // Use '!' instead of '\' so ESCAPE works identically on MySQL, MariaDB,
        // PostgreSQL, and SQLite regardless of NO_BACKSLASH_ESCAPES SQL mode.
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<int, int|string>
     */
    private function normalizeKeysForModel(Model $model, array $ids): array
    {
        if ($model->getKeyType() !== 'int') {
            return $ids;
        }

        $normalized = [];
        foreach ($ids as $id) {
            $normalized[] = ctype_digit($id) ? (int) $id : $id;
        }

        return $normalized;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, string>  $qualifiedColumns
     */
    private function applySqlPredicate(Builder $query, array $qualifiedColumns, string $term, string $mode): void
    {
        $escaped = self::escapeLike($term);

        if ($mode === 'exact') {
            foreach ($qualifiedColumns as $i => $column) {
                if ($i === 0) {
                    $query->where($column, '=', $term);
                } else {
                    $query->orWhere($column, '=', $term);
                }
            }

            return;
        }

        if ($mode === 'prefix') {
            $tokens = $this->splitTokens($term);
            if ($tokens === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            foreach ($tokens as $token) {
                $escapedToken = self::escapeLike($token);
                $pattern = $escapedToken.'%';
                $altPattern = '% '.$escapedToken.'%';

                $query->where(function (Builder $tokenGroup) use ($qualifiedColumns, $pattern, $altPattern): void {
                    foreach ($qualifiedColumns as $i => $column) {
                        $callback = function (Builder $col) use ($column, $pattern, $altPattern): void {
                            $this->whereLikeEscaped($col, $column, $pattern, 'and');
                            $this->whereLikeEscaped($col, $column, $altPattern, 'or');
                        };
                        if ($i === 0) {
                            $tokenGroup->where($callback);
                        } else {
                            $tokenGroup->orWhere($callback);
                        }
                    }
                });
            }

            return;
        }

        if ($mode === 'tokens') {
            $tokens = $this->splitTokens($term);
            if ($tokens === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            foreach ($tokens as $token) {
                $pattern = '%'.self::escapeLike($token).'%';
                $query->where(function (Builder $tokenGroup) use ($qualifiedColumns, $pattern): void {
                    foreach ($qualifiedColumns as $i => $column) {
                        $this->whereLikeEscaped($tokenGroup, $column, $pattern, $i === 0 ? 'and' : 'or');
                    }
                });
            }

            return;
        }

        // Default: literal substring ('contains') with escaped SQL wildcards
        $pattern = '%'.$escaped.'%';
        foreach ($qualifiedColumns as $i => $column) {
            $this->whereLikeEscaped($query, $column, $pattern, $i === 0 ? 'and' : 'or');
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function whereLikeEscaped(Builder $query, string $qualifiedColumn, string $pattern, string $boolean): void
    {
        $baseQuery = $query->getQuery();
        $wrapped = $baseQuery->getGrammar()->wrap($qualifiedColumn);
        // Column identifier is strictly validated against COLUMN_IDENTIFIER_PATTERN and grammar-wrapped.
        /** @phpstan-ignore argument.type */
        $baseQuery->whereRaw($wrapped.' LIKE ? ESCAPE \'!\'', [$pattern], $boolean);
    }

    /**
     * @return array<int, string>
     */
    private function splitTokens(string $term): array
    {
        $parts = preg_split('/\s+/u', trim($term));
        if (! is_array($parts)) {
            return [];
        }

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
