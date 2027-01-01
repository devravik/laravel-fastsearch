<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Contracts;

interface EngineInterface
{
    public function isAvailable(): bool;

    /**
     * @return array<string, mixed>
     */
    public function ping(): array;

    /**
     * @return array<string, mixed>
     */
    public function stats(?string $index = null): array;

    /**
     * Execute a search request and return matching external primary keys.
     *
     * Must throw CandidateLimitExceededException rather than silently
     * returning a truncated candidate set unless $paginate is true.
     *
     * @param  array<int, string>  $fields
     * @param  array<string, mixed>  $filters
     * @param  array<int, array{field: string, direction: string}>  $sort
     * @param  array<int, string>  $facets
     * @return array{ids: array<int, string>, scores?: array<int, int>, hits?: array<int, array{id: string, document: array<string, mixed>|null}>, facets?: array<string, array<string, int>>, total_candidates: int, count_mode?: string, total_is_exact?: bool, has_more?: bool, truncated: bool, generation?: int, latency_us?: int}
     */
    public function search(
        string $index,
        string $query,
        string $mode,
        array $fields,
        int $limit,
        array $filters = [],
        bool $includeStored = false,
        array $sort = [],
        int $offset = 0,
        bool $paginate = false,
        bool $rank = false,
        array $facets = [],
        string $countMode = 'exact',
        int $countLimit = 1000
    ): array;

    /**
     * @param  array<int, array{id: string, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>, sorts?: array<string, int|float|bool|string|null>, stored?: array<string, mixed>}>  $documents
     * @param  array<string, string>  $filterSchema
     * @param  array<string, string>  $sortSchema
     * @return array<string, mixed>
     */
    public function indexBatch(string $index, array $documents, array $filterSchema = [], array $sortSchema = []): array;

    /**
     * @param  array<int, string>  $ids
     * @return array<string, mixed>
     */
    public function deleteBatch(string $index, array $ids): array;

    /**
     * @return array<string, mixed>
     */
    public function commit(string $index): array;

    /**
     * @return array<string, mixed>
     */
    public function dropIndex(string $index): array;

    /**
     * @return array<string, mixed>
     */
    public function compact(string $index): array;

    /**
     * @return array<string, mixed>
     */
    public function verify(string $index): array;

    /**
     * Return prefix autocomplete suggestions ordered by frequency then term.
     *
     * @return array<int, string>
     */
    public function suggest(string $index, string $prefix, int $limit = 10): array;

    /**
     * Execute typo-tolerant Damerau-Levenshtein search (max distance capped at 2).
     *
     * @param  array<int, string>  $fields
     * @return array{ids: array<int, string>, scores: array<int, int>, total_candidates: int, truncated: bool}
     */
    public function fuzzy(
        string $index,
        string $query,
        array $fields = [],
        int $maxDistance = 1,
        int $limit = 50
    ): array;
}
