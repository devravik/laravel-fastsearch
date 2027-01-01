<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Installation;

/**
 * Structured outcome for a single installation or environment diagnostic check.
 */
final class RequirementResult
{
    public const STATUS_PASS = 'PASS';

    public const STATUS_WARN = 'WARN';

    public const STATUS_FAIL = 'FAIL';

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $category,
        public readonly string $key,
        public readonly string $label,
        public readonly string $status,
        public readonly string $summary,
        public readonly ?string $remediation = null,
        public readonly bool $blocking = false,
        public readonly array $metadata = [],
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function pass(
        string $category,
        string $key,
        string $label,
        string $summary,
        array $metadata = [],
    ): self {
        return new self($category, $key, $label, self::STATUS_PASS, $summary, null, false, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function warn(
        string $category,
        string $key,
        string $label,
        string $summary,
        ?string $remediation = null,
        array $metadata = [],
    ): self {
        return new self($category, $key, $label, self::STATUS_WARN, $summary, $remediation, false, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function fail(
        string $category,
        string $key,
        string $label,
        string $summary,
        ?string $remediation = null,
        bool $blocking = true,
        array $metadata = [],
    ): self {
        return new self($category, $key, $label, self::STATUS_FAIL, $summary, $remediation, $blocking, $metadata);
    }

    public function isPass(): bool
    {
        return $this->status === self::STATUS_PASS;
    }

    public function isWarn(): bool
    {
        return $this->status === self::STATUS_WARN;
    }

    public function isFail(): bool
    {
        return $this->status === self::STATUS_FAIL;
    }

    public function isBlocking(): bool
    {
        return $this->status === self::STATUS_FAIL && $this->blocking;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'key' => $this->key,
            'label' => $this->label,
            'status' => $this->status,
            'summary' => $this->summary,
            'remediation' => $this->remediation,
            'blocking' => $this->blocking,
            'metadata' => $this->metadata,
        ];
    }
}
