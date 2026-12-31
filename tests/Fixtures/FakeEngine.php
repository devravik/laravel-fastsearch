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
        array $filters = []
    ): array {
        $this->searchCount++;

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
    public function indexBatch(string $index, array $documents): array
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
}
