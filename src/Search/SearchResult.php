<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Search;

use ArrayIterator;
use Countable;
use Illuminate\Pagination\LengthAwarePaginator;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, SearchHit>
 */
final readonly class SearchResult implements Countable, IteratorAggregate
{
    /**
     * @param  array<int, SearchHit>  $hits
     * @param  array<string, array<string, int>>  $facets
     */
    public function __construct(
        private array $hits,
        private int $total,
        private int $perPage,
        private int $currentPage,
        private int $latencyUs = 0,
        private ?int $generation = null,
        private array $facets = [],
        private string $countMode = 'exact',
        private bool $totalIsExact = true,
        private ?bool $hasMore = null,
        private ?int $maxTotalHits = null,
    ) {}

    public function countMode(): string
    {
        return $this->countMode;
    }

    public function totalRelation(): string
    {
        return $this->totalIsExact ? 'eq' : 'gte';
    }

    public function maxTotalHits(): ?int
    {
        return $this->maxTotalHits;
    }

    public function totalIsExact(): bool
    {
        return $this->totalIsExact;
    }

    public function hasMore(): bool
    {
        if ($this->hasMore !== null) {
            return $this->hasMore;
        }

        return ($this->currentPage * $this->perPage) < $this->total;
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function facets(): array
    {
        return $this->facets;
    }

    /**
     * @return array<int, SearchHit>
     */
    public function hits(): array
    {
        return $this->hits;
    }

    /**
     * @return array<int, string>
     */
    public function ids(): array
    {
        $ids = [];
        foreach ($this->hits as $hit) {
            $ids[] = $hit->id();
        }

        return $ids;
    }

    public function total(): int
    {
        return $this->total;
    }

    public function perPage(): int
    {
        return $this->perPage;
    }

    public function currentPage(): int
    {
        return $this->currentPage;
    }

    public function lastPage(): int
    {
        if ($this->total <= 0) {
            return 1;
        }

        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }

    public function latencyUs(): int
    {
        return $this->latencyUs;
    }

    public function generation(): ?int
    {
        return $this->generation;
    }

    public function count(): int
    {
        return count($this->hits);
    }

    public function isEmpty(): bool
    {
        return $this->hits === [];
    }

    /**
     * @return Traversable<int, SearchHit>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->hits);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'hits' => array_map(static fn (SearchHit $hit): array => [
                'id' => $hit->id(),
                'document' => $hit->document(),
                'score' => $hit->score(),
            ], $this->hits),
            'total' => $this->total,
            'total_relation' => $this->totalRelation(),
            'total_is_exact' => $this->totalIsExact,
            'count_mode' => $this->countMode,
            'max_total_hits' => $this->maxTotalHits,
            'page' => $this->currentPage,
            'per_page' => $this->perPage,
            'has_more' => $this->hasMore(),
            'facets' => $this->facets,
        ];
    }

    /**
     * @return LengthAwarePaginator<int, SearchHit>
     */
    public function toPaginator(): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            $this->hits,
            $this->total,
            $this->perPage,
            $this->currentPage,
        );
    }
}
