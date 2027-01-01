<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Query;

use DevRavik\FastSearch\Exceptions\FastSearchException;

final readonly class QueryPlanner
{
    public const STRATEGY_NATIVE = 'native';

    public const STRATEGY_SQL_FALLBACK = 'sql_fallback';

    public const POLICY_NATIVE = 'native';

    public const POLICY_VERIFIED = 'verified';

    public const POLICY_FALLBACK = 'fallback';

    public const SUPPORTED_POLICIES = [
        self::POLICY_NATIVE,
        self::POLICY_VERIFIED,
        self::POLICY_FALLBACK,
    ];

    public const SUPPORTED_MODES = ['exact', 'prefix', 'contains', 'tokens'];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private array $config = []
    ) {}

    public function policy(): string
    {
        $searchCfg = is_array($this->config['search'] ?? null) ? $this->config['search'] : [];
        $policy = $searchCfg['policy'] ?? self::POLICY_NATIVE;
        if (! is_string($policy) || ! in_array($policy, self::SUPPORTED_POLICIES, true)) {
            throw new FastSearchException('Unsupported FastSearch search policy.');
        }

        return $policy;
    }

    public function shouldVerifySql(): bool
    {
        return $this->policy() === self::POLICY_VERIFIED;
    }

    public function allowsFallbackFor(string $condition): bool
    {
        $policy = $this->policy();
        $searchCfg = is_array($this->config['search'] ?? null) ? $this->config['search'] : [];
        $fallbackCfg = is_array($this->config['fallback'] ?? null) ? $this->config['fallback'] : [];

        $searchKey = match ($condition) {
            'unavailable' => 'fallback_on_unavailable',
            'stale_index' => 'fallback_on_stale_index',
            'candidate_limit' => 'fallback_on_candidate_limit',
            'active_transaction' => 'fallback_on_active_transaction',
            default => null,
        };

        if ($searchKey !== null && isset($searchCfg[$searchKey])) {
            return (bool) $searchCfg[$searchKey];
        }

        if ($policy === self::POLICY_FALLBACK) {
            return true;
        }

        $legacyKey = match ($condition) {
            'unavailable' => 'on_unavailable',
            'stale_index' => 'on_stale_index',
            'candidate_limit' => 'on_candidate_limit',
            'active_transaction' => 'on_active_transaction',
            default => null,
        };

        if ($legacyKey !== null && array_key_exists($legacyKey, $fallbackCfg) && (bool) ($fallbackCfg['enabled'] ?? false)) {
            return (bool) $fallbackCfg[$legacyKey];
        }

        return false;
    }

    /**
     * @param  array<int, string>  $columns
     * @return array{strategy: string, policy: string, verify_sql: bool, reason: ?string}
     */
    public function plan(
        string $query,
        string $mode,
        array $columns,
        bool $engineAvailable,
        int $transactionLevel = 0,
        ?float $indexLagSeconds = null
    ): array {
        $policy = $this->policy();
        $verifySql = $policy === self::POLICY_VERIFIED;

        if (! (bool) ($this->config['enabled'] ?? true)) {
            return $this->fallbackOrThrow('disabled', $policy, $verifySql, 'FastSearch is disabled.');
        }

        if ($columns === []) {
            return $this->fallbackOrThrow('no_searchable_columns', $policy, $verifySql, 'No searchable columns configured.');
        }

        $trimmed = trim($query);
        if ($trimmed === '') {
            return [
                'strategy' => self::STRATEGY_SQL_FALLBACK,
                'policy' => $policy,
                'verify_sql' => $verifySql,
                'reason' => 'empty_query',
            ];
        }

        $maxLength = (int) ($this->config['max_query_length'] ?? 256);
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            return $this->fallbackOrThrow('query_too_long', $policy, $verifySql, 'Search query exceeded maximum allowed length.');
        }

        if (! in_array($mode, self::SUPPORTED_MODES, true)) {
            return $this->fallbackOrThrow('unsupported_mode', $policy, $verifySql, "Unsupported search mode '{$mode}'.");
        }

        if ($transactionLevel > 0 && $this->allowsFallbackFor('active_transaction')) {
            return $this->fallback('active_transaction', $policy, $verifySql);
        }
        if ($transactionLevel > 0 && $policy !== self::POLICY_FALLBACK) {
            // In native/verified policies without explicit fallback_on_active_transaction,
            // uncommitted transaction writes are not yet in the native index; require explicit fallback or proceed only if allowed.
            throw new FastSearchException('Native FastSearch cannot run inside an active database transaction without fallback_on_active_transaction enabled.');
        }

        $maxLag = (float) ($this->config['max_index_lag_seconds'] ?? 5);
        if ($indexLagSeconds !== null && $indexLagSeconds > $maxLag) {
            if ($this->allowsFallbackFor('stale_index')) {
                return $this->fallback('stale_index', $policy, $verifySql);
            }

            throw new FastSearchException('FastSearch index lag exceeded max_index_lag_seconds.');
        }

        if (! $engineAvailable) {
            if ($this->allowsFallbackFor('unavailable')) {
                return $this->fallback('engine_unavailable', $policy, $verifySql);
            }

            return [
                'strategy' => self::STRATEGY_NATIVE,
                'policy' => $policy,
                'verify_sql' => $verifySql,
                'reason' => 'engine_unavailable',
            ];
        }

        return [
            'strategy' => self::STRATEGY_NATIVE,
            'policy' => $policy,
            'verify_sql' => $verifySql,
            'reason' => null,
        ];
    }

    /**
     * @return array{strategy: string, policy: string, verify_sql: bool, reason: string}
     */
    private function fallback(string $reason, string $policy, bool $verifySql): array
    {
        return [
            'strategy' => self::STRATEGY_SQL_FALLBACK,
            'policy' => $policy,
            'verify_sql' => $verifySql,
            'reason' => $reason,
        ];
    }

    /**
     * @return array{strategy: string, policy: string, verify_sql: bool, reason: string}
     */
    private function fallbackOrThrow(string $reason, string $policy, bool $verifySql, string $message): array
    {
        if ($policy === self::POLICY_FALLBACK) {
            return $this->fallback($reason, $policy, $verifySql);
        }

        throw new FastSearchException($message);
    }
}
