<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Search;

use DateTimeInterface;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Query\QueryPlanner;

/**
 * Mode C — Direct Index Search builder executing search, filtering, ranking,
 * sorting, and pagination directly in Blood with zero SQL queries (ADR-006).
 */
final class DirectSearchBuilder
{
    private string $query = '';

    private string $mode = 'contains';

    /** @var array<int, string> */
    private array $fields = [];

    /** @var array<int, array<string, mixed>> */
    private array $filters = [];

    /** @var array<int, array{field: string, direction: string}> */
    private array $sorts = [];

    /** @var array<int, string> */
    private array $facets = [];

    private bool $includeStored = true;

    private bool $rank = false;

    private int $fuzzyDistance = 1;

    private string $countMode = 'exact';

    private int $countLimit = 1000;

    private ?int $maxTotalHits = null;

    /** @var array<string, mixed>|null */
    private ?array $tenantFilter = null;

    /** @var (callable(string): (array<string, mixed>|null))|null */
    private $authorizer;

    /**
     * @param  array<string, mixed>  $config
     * @param  (callable(string): (array<string, mixed>|null))|null  $authorizer
     */
    public function __construct(
        private readonly EngineInterface $engine,
        private readonly string $index,
        private readonly array $config = [],
        ?callable $authorizer = null,
    ) {
        $this->authorizer = $authorizer;

        $pagination = is_array($config['pagination'] ?? null) ? $config['pagination'] : [];
        $indexCfg = is_array($pagination['indexes'][$index] ?? null) ? $pagination['indexes'][$index] : [];

        $rawMax = $indexCfg['max_total_hits'] ?? $pagination['max_total_hits'] ?? null;
        if (is_int($rawMax) || (is_string($rawMax) && is_numeric($rawMax))) {
            $this->maxTotalHits = max(1, (int) $rawMax);
        }

        $rawMode = $indexCfg['count_mode'] ?? $pagination['count_mode'] ?? 'exact';
        if (is_string($rawMode) && in_array($rawMode, ['exact', 'bounded', 'none'], true)) {
            $this->countMode = $rawMode;
        }
        $this->countLimit = $this->countMode === 'bounded' ? ($this->maxTotalHits ?? 1000) : 0;
    }

    /**
     * @param  array<int, string>|null  $fields
     */
    public function search(string $query, ?array $fields = null, string $mode = 'contains'): self
    {
        if ($mode !== 'fuzzy' && ! in_array($mode, QueryPlanner::SUPPORTED_MODES, true)) {
            throw new FastSearchException("Unsupported search mode '{$mode}'.");
        }

        $this->query = $query;
        $this->mode = $mode;
        if ($fields !== null) {
            $this->fields = array_values($fields);
        }

        return $this;
    }

    public function fuzzyDistance(int $distance): self
    {
        $this->fuzzyDistance = max(0, min(2, $distance));

        return $this;
    }

    /**
     * @param  array<int, string>  $fields
     */
    public function inFields(array $fields): self
    {
        $this->fields = array_values($fields);

        return $this;
    }

    public function forTenant(int|string $tenantId, ?string $column = null): self
    {
        $directCfg = is_array($this->config['direct_search'] ?? null) ? $this->config['direct_search'] : [];
        $col = $column ?? (is_string($directCfg['tenant_column'] ?? null) ? $directCfg['tenant_column'] : 'tenant_id');

        $this->tenantFilter = [
            'field' => $col,
            'op' => 'eq',
            'value' => $tenantId,
        ];

        return $this;
    }

    public function where(string $field, mixed $operatorOrValue, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $op = '=';
            $val = $operatorOrValue;
        } else {
            $op = (string) $operatorOrValue;
            $val = $value;
        }

        if ($op === '=' || $op === 'eq') {
            if ($val === null) {
                $this->filters[] = ['field' => $field, 'op' => 'is_null'];
            } else {
                $this->filters[] = ['field' => $field, 'op' => 'eq', 'value' => $this->normalizeValue($val)];
            }

            return $this;
        }

        if ($op === '>=' || $op === 'gte') {
            $this->filters[] = ['field' => $field, 'op' => 'range', 'min' => $this->normalizeNumeric($val), 'max' => null];

            return $this;
        }

        if ($op === '<=' || $op === 'lte') {
            $this->filters[] = ['field' => $field, 'op' => 'range', 'min' => null, 'max' => $this->normalizeNumeric($val)];

            return $this;
        }

        if ($op === '>' && (is_int($val) || is_float($val))) {
            $min = is_int($val) ? $val + 1 : $val + 1e-9;
            $this->filters[] = ['field' => $field, 'op' => 'range', 'min' => $min, 'max' => null];

            return $this;
        }

        if ($op === '<' && (is_int($val) || is_float($val))) {
            $max = is_int($val) ? $val - 1 : $val - 1e-9;
            $this->filters[] = ['field' => $field, 'op' => 'range', 'min' => null, 'max' => $max];

            return $this;
        }

        throw new FastSearchException("Unsupported filter operator '{$op}' in DirectSearchBuilder.");
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public function whereIn(string $field, array $values): self
    {
        $normalized = [];
        foreach ($values as $v) {
            $normalized[] = $this->normalizeValue($v);
        }
        $this->filters[] = ['field' => $field, 'op' => 'in', 'values' => $normalized];

        return $this;
    }

    /**
     * @param  array{0: mixed, 1: mixed}  $range
     */
    public function whereBetween(string $field, array $range): self
    {
        $this->filters[] = [
            'field' => $field,
            'op' => 'range',
            'min' => $this->normalizeNumeric($range[0]),
            'max' => $this->normalizeNumeric($range[1]),
        ];

        return $this;
    }

    public function whereNull(string $field): self
    {
        $this->filters[] = ['field' => $field, 'op' => 'is_null'];

        return $this;
    }

    public function whereNotNull(string $field): self
    {
        $this->filters[] = ['field' => $field, 'op' => 'is_not_null'];

        return $this;
    }

    public function orderBy(string $field, string $direction = 'asc'): self
    {
        $dir = strtolower($direction) === 'desc' ? 'desc' : 'asc';
        $this->sorts[] = ['field' => $field, 'direction' => $dir];

        return $this;
    }

    public function rank(bool $enabled = true): self
    {
        $this->rank = $enabled;

        return $this;
    }

    public function includeStored(bool $enabled = true): self
    {
        $this->includeStored = $enabled;

        return $this;
    }

    /**
     * @param  array<int, string>  $fields
     */
    public function facets(array $fields): self
    {
        $this->facets = array_values($fields);

        return $this;
    }

    public function maxTotalHits(?int $limit): self
    {
        $this->maxTotalHits = $limit !== null ? max(1, $limit) : null;

        return $this;
    }

    public function countExact(): self
    {
        $this->countMode = 'exact';
        $this->countLimit = 0;

        return $this;
    }

    public function countBounded(int $limit = 1000): self
    {
        $this->countMode = 'bounded';
        $this->countLimit = max(1, $limit);

        return $this;
    }

    public function get(int $limit = 5000): SearchResult
    {
        return $this->execute($limit, 0, 1, false, $this->countMode, $this->countLimit);
    }

    public function paginate(int $perPage = 20, int $page = 1): SearchResult
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        return $this->execute($perPage, $offset, $page, true, $this->countMode, $this->countLimit);
    }

    public function simplePaginate(int $perPage = 20, int $page = 1): SearchResult
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;

        return $this->execute($perPage, $offset, $page, true, 'none', 0);
    }

    /**
     * @param  array<int, string>|null  $fields
     */
    public function fuzzy(?string $query = null, ?array $fields = null, int $maxDistance = 1, int $limit = 50): SearchResult
    {
        $filterAst = $this->buildAuthorizedFilterAst();
        if ($filterAst !== []) {
            throw new FastSearchException('Direct fuzzy search does not currently support pre-filtered tenant or where constraints.');
        }
        if ($this->sorts !== [] || $this->facets !== []) {
            throw new FastSearchException('Direct fuzzy search does not currently support orderBy or facets.');
        }

        $q = $query ?? $this->query;
        $f = $fields !== null ? array_values($fields) : $this->fields;
        $res = $this->engine->fuzzy($this->index, $q, $f, $maxDistance, $limit);
        $scores = $res['scores'];
        $hits = [];
        foreach ($res['ids'] as $i => $id) {
            $hits[] = new SearchHit(
                $id,
                [],
                $scores[$i] ?? null,
            );
        }

        return new SearchResult(
            $hits,
            $res['total_candidates'],
            $limit,
            1,
            0,
            null,
            [],
            'exact',
            true,
            false,
            $this->maxTotalHits,
        );
    }

    private function execute(int $limit, int $offset, int $page, bool $paginate, string $countMode, int $countLimit): SearchResult
    {
        $filterAst = $this->buildAuthorizedFilterAst();
        $useRank = $this->rank || $this->sorts === [];

        if ($paginate && $this->maxTotalHits !== null && $offset >= $this->maxTotalHits) {
            return new SearchResult(
                [],
                $this->maxTotalHits,
                $limit,
                $page,
                0,
                null,
                [],
                $countMode,
                false,
                false,
                $this->maxTotalHits,
            );
        }

        $effectiveLimit = ($paginate && $this->maxTotalHits !== null)
            ? min($limit, $this->maxTotalHits - $offset)
            : $limit;

        if ($this->mode === 'fuzzy') {
            if ($filterAst !== []) {
                throw new FastSearchException('Direct fuzzy search does not currently support pre-filtered tenant or where constraints.');
            }
            if ($this->sorts !== [] || $this->facets !== []) {
                throw new FastSearchException('Direct fuzzy search does not currently support orderBy or facets.');
            }
            $res = $this->engine->fuzzy($this->index, $this->query, $this->fields, $this->fuzzyDistance, min(50000, $offset + $effectiveLimit));
            $scores = $res['scores'];
            $slicedIds = array_slice($res['ids'], $offset, $effectiveLimit);
            $slicedScores = array_slice($scores, $offset, $effectiveLimit);
            $hits = [];
            foreach ($slicedIds as $i => $id) {
                $hits[] = new SearchHit(
                    $id,
                    [],
                    $slicedScores[$i] ?? null,
                );
            }

            return new SearchResult(
                $hits,
                $res['total_candidates'],
                $limit,
                $page,
                0,
                null,
                [],
                $countMode,
                true,
                $res['total_candidates'] > ($offset + count($hits)),
                $this->maxTotalHits,
            );
        }

        $res = $this->engine->search(
            $this->index,
            $this->query,
            $this->mode,
            $this->fields,
            $effectiveLimit,
            $filterAst,
            $this->includeStored,
            $this->sorts,
            $offset,
            $paginate,
            $useRank,
            $this->facets,
            $countMode,
            $countLimit,
        );

        $scores = $res['scores'] ?? [];
        $hits = [];
        if ($this->includeStored && is_array($res['hits'] ?? null)) {
            foreach ($res['hits'] as $i => $hit) {
                $hits[] = new SearchHit(
                    $hit['id'],
                    $hit['document'] ?? [],
                    $scores[$i] ?? null,
                );
            }
        } else {
            foreach ($res['ids'] as $i => $id) {
                $hits[] = new SearchHit(
                    $id,
                    [],
                    $scores[$i] ?? null,
                );
            }
        }

        $hasMore = $res['has_more'] ?? null;
        if ($paginate && $this->maxTotalHits !== null && $offset + count($hits) >= $this->maxTotalHits) {
            $hasMore = false;
        }

        return new SearchResult(
            $hits,
            $res['total_candidates'],
            $limit,
            $page,
            $res['latency_us'] ?? 0,
            $res['generation'] ?? null,
            $res['facets'] ?? [],
            $res['count_mode'] ?? $countMode,
            $res['total_is_exact'] ?? ($countMode === 'exact'),
            $hasMore,
            $this->maxTotalHits,
        );
    }

    /**
     * Enforces FS-123 pre-pagination authorization and tenant isolation.
     *
     * @return array<string, mixed>
     */
    private function buildAuthorizedFilterAst(): array
    {
        $clauses = $this->filters;

        if ($this->authorizer !== null) {
            $authClause = ($this->authorizer)($this->index);
            if ($authClause === null || $authClause === []) {
                throw new FastSearchException("Direct search authorization denied for index '{$this->index}'.");
            }
            array_unshift($clauses, $authClause);
        }

        if ($this->tenantFilter !== null) {
            array_unshift($clauses, $this->tenantFilter);
        } else {
            $directCfg = is_array($this->config['direct_search'] ?? null) ? $this->config['direct_search'] : [];
            $requireTenant = (bool) ($directCfg['require_tenant'] ?? false);
            if ($requireTenant && $this->authorizer === null) {
                throw new FastSearchException("Direct search on index '{$this->index}' requires an active tenant or authorization scope.");
            }
        }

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

    private function normalizeValue(mixed $val): int|float|bool|string
    {
        if ($val instanceof DateTimeInterface) {
            return $val->getTimestamp();
        }
        if (is_int($val) || is_float($val) || is_bool($val)) {
            return $val;
        }
        if (is_scalar($val) || (is_object($val) && method_exists($val, '__toString'))) {
            return (string) $val;
        }

        throw new FastSearchException('Invalid filter value type in DirectSearchBuilder.');
    }

    private function normalizeNumeric(mixed $val): int|float|null
    {
        if ($val === null) {
            return null;
        }
        if ($val instanceof DateTimeInterface) {
            return $val->getTimestamp();
        }
        if (is_int($val) || is_float($val)) {
            return $val;
        }
        if (is_numeric($val)) {
            return str_contains((string) $val, '.') ? (float) $val : (int) $val;
        }
        if (is_string($val) && trim($val) !== '') {
            try {
                return (new \DateTimeImmutable($val))->getTimestamp();
            } catch (\Throwable) {
                // Fall through to FastSearchException below.
            }
        }

        throw new FastSearchException('Invalid numeric range bound in DirectSearchBuilder.');
    }
}
