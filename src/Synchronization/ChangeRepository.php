<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Durable outbox repository for incremental index synchronization (ADR-005).
 */
final readonly class ChangeRepository
{
    public const TABLE = 'fastsearch_changes';

    public const OP_UPSERT = 'upsert';

    public const OP_DELETE = 'delete';

    public function __construct(
        private ConnectionInterface $connection
    ) {}

    public function record(string $indexName, string $recordId, string $operation): void
    {
        $this->connection->table(self::TABLE)->insert([
            'index_name' => $indexName,
            'record_id' => $recordId,
            'operation' => $operation,
            'attempts' => 0,
            'last_error' => null,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return Collection<int, stdClass>
     */
    public function pending(int $limit = 500, int $maxAttempts = 5): Collection
    {
        return $this->connection->table(self::TABLE)
            ->where('attempts', '<', max(1, $maxAttempts))
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @param  array<int, int>  $ids
     */
    public function acknowledge(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->connection->table(self::TABLE)
            ->whereIn('id', $ids)
            ->delete();
    }

    /**
     * @param  array<int, int>  $ids
     */
    public function markFailed(array $ids, string $error): void
    {
        if ($ids === []) {
            return;
        }

        $safeError = substr($error, 0, 255);

        $this->connection->table(self::TABLE)
            ->whereIn('id', $ids)
            ->increment('attempts', 1, ['last_error' => $safeError]);
    }

    public function pendingCount(?string $indexName = null): int
    {
        $query = $this->connection->table(self::TABLE);
        if ($indexName !== null) {
            $query->where('index_name', $indexName);
        }

        return (int) $query->count();
    }

    public function failedCount(?string $indexName = null, int $maxAttempts = 5): int
    {
        $query = $this->connection->table(self::TABLE)
            ->where('attempts', '>=', max(1, $maxAttempts));
        if ($indexName !== null) {
            $query->where('index_name', $indexName);
        }

        return (int) $query->count();
    }

    public function lagSeconds(?string $indexName = null): ?float
    {
        $query = $this->connection->table(self::TABLE);
        if ($indexName !== null) {
            $query->where('index_name', $indexName);
        }

        $oldest = $query->orderBy('id')->value('created_at');
        if (! is_string($oldest) || $oldest === '') {
            return null;
        }

        $timestamp = strtotime($oldest.' UTC');
        if ($timestamp === false) {
            return null;
        }

        return max(0.0, (float) (time() - $timestamp));
    }

    public function purgeIndex(string $indexName): void
    {
        $this->connection->table(self::TABLE)
            ->where('index_name', $indexName)
            ->delete();
    }
}
