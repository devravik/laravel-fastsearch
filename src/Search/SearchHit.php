<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Search;

final readonly class SearchHit
{
    /**
     * @param  array<string, mixed>  $document
     */
    public function __construct(
        private string $id,
        private array $document = [],
        private ?int $score = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function document(): array
    {
        return $this->document;
    }

    public function score(): ?int
    {
        return $this->score;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->document) ? $this->document[$key] : $default;
    }

    /**
     * @return array{id: string, document: array<string, mixed>, score: ?int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'document' => $this->document,
            'score' => $this->score,
        ];
    }
}
