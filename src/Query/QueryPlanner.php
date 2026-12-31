<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Query;

final class QueryPlanner
{
    public const STRATEGY_NATIVE = 'native';

    public const STRATEGY_SQL_FALLBACK = 'sql_fallback';

    public const SUPPORTED_MODES = ['exact', 'prefix', 'contains', 'tokens'];

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    /**
     * @param  array<int, string>  $columns
     * @return array{strategy: string, reason: ?string}
     */
    public function plan(
        string $query,
        string $mode,
        array $columns,
        bool $engineAvailable,
        int $transactionLevel = 0,
        ?float $indexLagSeconds = null
    ): array {
        if (! (bool) ($this->config['enabled'] ?? true)) {
            return $this->fallback('disabled');
        }

        if ($columns === []) {
            return $this->fallback('no_searchable_columns');
        }

        $trimmed = trim($query);
        if ($trimmed === '') {
            return $this->fallback('empty_query');
        }

        $maxLength = (int) ($this->config['max_query_length'] ?? 256);
        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            return $this->fallback('query_too_long');
        }

        if (! in_array($mode, self::SUPPORTED_MODES, true)) {
            return $this->fallback('unsupported_mode');
        }

        $fallbackCfg = is_array($this->config['fallback'] ?? null) ? $this->config['fallback'] : [];

        if ($transactionLevel > 0 && (bool) ($fallbackCfg['on_active_transaction'] ?? true)) {
            return $this->fallback('active_transaction');
        }

        $maxLag = (float) ($this->config['max_index_lag_seconds'] ?? 5);
        if ($indexLagSeconds !== null && $indexLagSeconds > $maxLag && (bool) ($fallbackCfg['on_stale_index'] ?? true)) {
            return $this->fallback('stale_index');
        }

        if (! $engineAvailable) {
            return $this->fallback('engine_unavailable');
        }

        return [
            'strategy' => self::STRATEGY_NATIVE,
            'reason' => null,
        ];
    }

    /**
     * @return array{strategy: string, reason: string}
     */
    private function fallback(string $reason): array
    {
        return [
            'strategy' => self::STRATEGY_SQL_FALLBACK,
            'reason' => $reason,
        ];
    }
}
