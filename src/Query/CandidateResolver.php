<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Query;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use DevRavik\FastSearch\Exceptions\FastSearchException;

final readonly class CandidateResolver
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private EngineInterface $engine,
        private QueryPlanner $planner,
        private array $config = []
    ) {}

    /**
     * @param  array<int, string>  $columns
     * @param  array<string, mixed>  $filters
     * @return array{strategy: string, policy: string, verify_sql: bool, ids: array<int, string>, reason: ?string}
     */
    public function resolve(
        string $index,
        string $query,
        string $mode,
        array $columns,
        int $transactionLevel = 0,
        ?float $indexLagSeconds = null,
        array $filters = []
    ): array {
        $enabled = (bool) ($this->config['enabled'] ?? true);
        $available = $enabled && $this->engine->isAvailable();

        $decision = $this->planner->plan($query, $mode, $columns, $available, $transactionLevel, $indexLagSeconds);
        if ($decision['strategy'] !== QueryPlanner::STRATEGY_NATIVE) {
            return [
                'strategy' => QueryPlanner::STRATEGY_SQL_FALLBACK,
                'policy' => $decision['policy'],
                'verify_sql' => $decision['verify_sql'],
                'ids' => [],
                'reason' => $decision['reason'],
            ];
        }

        if ($decision['reason'] === 'engine_unavailable') {
            throw new EngineUnavailableException('FastSearch engine is unavailable and SQL fallback is disabled.');
        }

        $limit = max(1, (int) ($this->config['max_candidate_ids'] ?? 5000));

        try {
            $result = $this->engine->search($index, $query, $mode, $columns, $limit, $filters);

            if ($result['truncated']) {
                if ($this->planner->allowsFallbackFor('candidate_limit')) {
                    return [
                        'strategy' => QueryPlanner::STRATEGY_SQL_FALLBACK,
                        'policy' => $decision['policy'],
                        'verify_sql' => $decision['verify_sql'],
                        'ids' => [],
                        'reason' => 'candidate_limit_exceeded',
                    ];
                }
                throw new CandidateLimitExceededException('FastSearch candidate set exceeded configured limit.');
            }

            return [
                'strategy' => QueryPlanner::STRATEGY_NATIVE,
                'policy' => $decision['policy'],
                'verify_sql' => $decision['verify_sql'],
                'ids' => $result['ids'],
                'reason' => null,
            ];
        } catch (CandidateLimitExceededException $e) {
            if ($this->planner->allowsFallbackFor('candidate_limit')) {
                return [
                    'strategy' => QueryPlanner::STRATEGY_SQL_FALLBACK,
                    'policy' => $decision['policy'],
                    'verify_sql' => $decision['verify_sql'],
                    'ids' => [],
                    'reason' => 'candidate_limit_exceeded',
                ];
            }
            throw $e;
        } catch (EngineUnavailableException $e) {
            if ($this->planner->allowsFallbackFor('unavailable')) {
                return [
                    'strategy' => QueryPlanner::STRATEGY_SQL_FALLBACK,
                    'policy' => $decision['policy'],
                    'verify_sql' => $decision['verify_sql'],
                    'ids' => [],
                    'reason' => 'engine_unavailable',
                ];
            }
            throw $e;
        } catch (FastSearchException $e) {
            if ($this->planner->allowsFallbackFor('unavailable')) {
                return [
                    'strategy' => QueryPlanner::STRATEGY_SQL_FALLBACK,
                    'policy' => $decision['policy'],
                    'verify_sql' => $decision['verify_sql'],
                    'ids' => [],
                    'reason' => 'engine_error',
                ];
            }
            throw $e;
        }
    }
}
