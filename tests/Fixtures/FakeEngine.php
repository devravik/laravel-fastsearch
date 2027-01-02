<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Fixtures;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\EngineUnavailableException;

final class FakeEngine implements EngineInterface
{
    public bool $available = true;

    public bool $throwUnavailable = false;

    public bool $simulateTruncated = false;

    public int $commitCount = 0;

    public int $compactCount = 0;

    public int $verifyCount = 0;

    public int $dropCount = 0;

    public int $searchCount = 0;

    /** @var array<string, array<string, array<string, string>>> */
    public array $indexes = [];

    /** @var array<int, string>|null */
    public ?array $forcedSearchIds = null;

    /** @var array<string, mixed> */
    public array $lastSearchFilters = [];

    public function isAvailable(): bool
    {
        return $this->available;
    }

    /**
     * @return array<string, mixed>
     */
    public function ping(): array
    {
        if (! $this->available || $this->throwUnavailable) {
            throw new EngineUnavailableException('Fake engine unavailable.');
        }

        return [
            'status' => 'ok',
            'code' => 'OK',
            'protocol_version' => 1,
            'engine_version' => '0.1.0-fake',
            'data' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(?string $index = null): array
    {
        if ($index !== null) {
            return [
                'index' => $index,
                'active_docs' => count($this->indexes[$index] ?? []),
                'generation' => $this->commitCount,
            ];
        }

        return [
            'index_count' => count($this->indexes),
            'generation' => $this->commitCount,
        ];
    }

    /**
     * @param  array<int, string>  $fields
     * @param  array<string, mixed>  $filters
     * @return array{ids: array<int, string>, total_candidates: int, truncated: bool}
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
    ): array {
        $this->searchCount++;
        $this->lastSearchFilters = $filters;

        if ($this->throwUnavailable || ! $this->available) {
            throw new EngineUnavailableException('Fake engine unavailable.');
        }

        if ($this->simulateTruncated) {
            throw new CandidateLimitExceededException('Candidate limit exceeded.');
        }

        if ($this->forcedSearchIds !== null) {
            return [
                'ids' => $this->forcedSearchIds,
                'total_candidates' => count($this->forcedSearchIds),
                'truncated' => false,
            ];
        }

        $needle = mb_strtolower(trim($query), 'UTF-8');
        $docs = $this->indexes[$index] ?? [];
        $ids = [];

        foreach ($docs as $id => $docFields) {
            $matched = false;
            foreach ($fields as $field) {
                $val = mb_strtolower($docFields[$field] ?? '', 'UTF-8');
                if ($mode === 'exact' && $val === $needle) {
                    $matched = true;
                    break;
                }
                if ($mode === 'contains' && $needle !== '' && str_contains($val, $needle)) {
                    $matched = true;
                    break;
                }
                if ($mode === 'prefix') {
                    $tokens = preg_split('/\s+/u', $needle) ?: [];
                    $all = true;
                    foreach ($tokens as $tok) {
                        if ($tok !== '' && ! str_starts_with($val, $tok) && ! str_contains($val, ' '.$tok)) {
                            $all = false;
                            break;
                        }
                    }
                    if ($all && $tokens !== []) {
                        $matched = true;
                        break;
                    }
                }
                if ($mode === 'tokens') {
                    $tokens = preg_split('/\s+/u', $needle) ?: [];
                    $all = true;
                    foreach ($tokens as $tok) {
                        if ($tok !== '' && ! str_contains($val, $tok)) {
                            $all = false;
                            break;
                        }
                    }
                    if ($all && $tokens !== []) {
                        $matched = true;
                        break;
                    }
                }
            }

            if ($matched) {
                $ids[] = (string) $id;
            }
        }

        if (count($ids) > $limit) {
            throw new CandidateLimitExceededException('Candidate limit exceeded.');
        }

        return [
            'ids' => $ids,
            'total_candidates' => count($ids),
            'truncated' => false,
        ];
    }

    /**
     * @param  array<int, array{id: string, fields: array<string, string>}>  $documents
     * @return array<string, mixed>
     */
    public function indexBatch(string $index, array $documents, array $filterSchema = [], array $sortSchema = []): array
    {
        if ($this->throwUnavailable) {
            throw new EngineUnavailableException('Fake engine unavailable.');
        }

        if (! isset($this->indexes[$index])) {
            $this->indexes[$index] = [];
        }

        foreach ($documents as $doc) {
            $this->indexes[$index][$doc['id']] = $doc['fields'];
        }

        return ['indexed' => count($documents)];
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, mixed>
     */
    public function deleteBatch(string $index, array $ids): array
    {
        if ($this->throwUnavailable) {
            throw new EngineUnavailableException('Fake engine unavailable.');
        }

        foreach ($ids as $id) {
            unset($this->indexes[$index][$id]);
        }

        return ['deleted' => count($ids)];
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(string $index): array
    {
        if ($this->throwUnavailable) {
            throw new EngineUnavailableException('Fake engine unavailable.');
        }

        $this->commitCount++;

        return ['generation' => $this->commitCount];
    }

    /**
     * @return array<string, mixed>
     */
    public function dropIndex(string $index): array
    {
        $this->dropCount++;
        unset($this->indexes[$index]);

        return ['dropped' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function compact(string $index): array
    {
        $this->compactCount++;

        return ['compacted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(string $index): array
    {
        $this->verifyCount++;

        return ['valid' => true];
    }

    /**
     * @return array<int, string>
     */
    public function suggest(string $index, string $prefix, int $limit = 10): array
    {
        $needle = mb_strtolower(trim($prefix), 'UTF-8');
        if ($needle === '') {
            return [];
        }

        $counts = [];
        foreach ($this->indexes[$index] ?? [] as $docFields) {
            $seen = [];
            foreach ($docFields as $value) {
                foreach (preg_split('/[^a-z0-9]+/i', mb_strtolower($value, 'UTF-8')) ?: [] as $tok) {
                    if ($tok !== '' && str_starts_with($tok, $needle) && ! isset($seen[$tok])) {
                        $seen[$tok] = true;
                        $counts[$tok] = ($counts[$tok] ?? 0) + 1;
                    }
                }
            }
        }

        uksort($counts, static function (string $a, string $b) use ($counts): int {
            return ($counts[$b] <=> $counts[$a]) ?: strcmp($a, $b);
        });

        return array_slice(array_keys($counts), 0, max(1, $limit));
    }

    /**
     * @param  array<int, string>  $fields
     * @return array{ids: array<int, string>, scores: array<int, int>, total_candidates: int, truncated: bool}
     */
    public function fuzzy(
        string $index,
        string $query,
        array $fields = [],
        int $maxDistance = 1,
        int $limit = 50
    ): array {
        $needle = mb_strtolower(trim($query), 'UTF-8');
        $ids = [];
        $scores = [];

        foreach ($this->indexes[$index] ?? [] as $id => $docFields) {
            $targetFields = $fields !== [] ? $fields : array_keys($docFields);
            foreach ($targetFields as $field) {
                foreach (preg_split('/[^a-z0-9]+/i', mb_strtolower($docFields[$field] ?? '', 'UTF-8')) ?: [] as $tok) {
                    if ($tok !== '' && levenshtein($tok, $needle) <= $maxDistance) {
                        $ids[] = (string) $id;
                        $scores[] = max(1, ($maxDistance + 1) - levenshtein($tok, $needle));
                        break 2;
                    }
                }
            }
        }

        return [
            'ids' => $ids,
            'scores' => $scores,
            'total_candidates' => count($ids),
            'truncated' => false,
        ];
    }
}
