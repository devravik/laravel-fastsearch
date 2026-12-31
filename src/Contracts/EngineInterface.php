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
     * returning a truncated candidate set.
     *
     * @param  array<int, string>  $fields
     * @param  array<string, mixed>  $filters
     * @return array{ids: array<int, string>, total_candidates: int, truncated: bool, generation?: int, latency_us?: int}
     */
    public function search(
        string $index,
        string $query,
        string $mode,
        array $fields,
        int $limit,
        array $filters = []
    ): array;

    /**
     * @param  array<int, array{id: string, fields: array<string, string>}>  $documents
     * @return array<string, mixed>
     */
    public function indexBatch(string $index, array $documents): array;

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
}
