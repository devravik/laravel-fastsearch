<?php

declare(strict_types=1);

namespace DevRavik\FastSearch;

use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\IndexManager;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use DevRavik\FastSearch\Query\CandidateResolver;
use DevRavik\FastSearch\Query\FilterPushdown;
use DevRavik\FastSearch\Query\SearchBuilder;
use DevRavik\FastSearch\Search\DirectSearchBuilder;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

final class FastSearchManager
{
    private EngineInterface $engine;

    private ModelRegistry $registry;

    private IndexManager $indexes;

    private CandidateResolver $resolver;

    private SearchBuilder $searchBuilder;

    private EngineLifecycle $lifecycle;

    private ?ChangeRepository $changes;

    /** @var array<string, mixed>|null */
    private ?array $lastResolution = null;

    /** @var array<string, callable(string): (array<string, mixed>|null)> */
    private array $authorizers = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        EngineInterface $engine,
        ModelRegistry $registry,
        IndexManager $indexes,
        CandidateResolver $resolver,
        SearchBuilder $searchBuilder,
        EngineLifecycle $lifecycle,
        ?ChangeRepository $changes = null,
        array $config = []
    ) {
        $this->engine = $engine;
        $this->registry = $registry;
        $this->indexes = $indexes;
        $this->resolver = $resolver;
        $this->searchBuilder = $searchBuilder;
        $this->lifecycle = $lifecycle;
        $this->changes = $changes;
        $this->config = $config;
    }

    /** @var array<string, mixed> */
    private array $config;

    public function engine(): EngineInterface
    {
        return $this->engine;
    }

    public function registry(): ModelRegistry
    {
        return $this->registry;
    }

    public function indexes(): IndexManager
    {
        return $this->indexes;
    }

    public function lifecycle(): EngineLifecycle
    {
        return $this->lifecycle;
    }

    public function index(string $index): DirectSearchBuilder
    {
        return new DirectSearchBuilder(
            $this->engine,
            $index,
            $this->config,
            $this->authorizers[$index] ?? ($this->authorizers['*'] ?? null),
        );
    }

    /**
     * Register an authorization/tenant-scoping callback for Direct Index Search (FS-123).
     *
     * @param  callable(string): (array<string, mixed>|null)  $resolver
     */
    public function authorizeIndex(string $index, callable $resolver): void
    {
        $this->authorizers[$index] = $resolver;
    }

    public function clearAuthorizers(): void
    {
        $this->authorizers = [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lastResolution(): ?array
    {
        return $this->lastResolution;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, string>|null  $columns
     * @return Builder<TModel>
     */
    public function applyScope(
        Builder $query,
        string $term,
        ?array $columns = null,
        string $mode = 'contains'
    ): Builder {
        $model = $query->getModel();
        $indexName = $this->registry->resolveIndexName($model);
        $modelConfig = $this->registry->configurationFor($model);
        $configured = $modelConfig['searchable'];

        if ($columns !== null && $columns !== []) {
            $targetColumns = array_values(array_intersect($columns, $configured));
            if ($targetColumns === []) {
                throw new FastSearchException('Requested search columns are not configured as searchable.');
            }
        } else {
            $targetColumns = $configured;
        }

        $transactionLevel = $model->getConnection()->transactionLevel();
        $lagSeconds = $this->currentLagSeconds($indexName);
        $pushedFilters = (new FilterPushdown)->extract($query, $modelConfig['filterable_types']);

        $resolution = $this->resolver->resolve(
            $indexName,
            $term,
            $mode,
            $targetColumns,
            $transactionLevel,
            $lagSeconds,
            $pushedFilters
        );

        $this->lastResolution = [
            'index' => $indexName,
            'policy' => $resolution['policy'],
            'strategy' => $resolution['strategy'],
            'reason' => $resolution['reason'],
            'candidate_count' => count($resolution['ids']),
            'pushed_filters' => $pushedFilters,
        ];

        return $this->searchBuilder->apply($query, $term, $targetColumns, $mode, $resolution);
    }

    /**
     * Apply the scope using an explicit resolution strategy (used for read-only benchmarking).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, string>  $columns
     * @return Builder<TModel>
     */
    public function applyScopeWithStrategy(
        Builder $query,
        string $term,
        array $columns,
        string $mode,
        string $strategy
    ): Builder {
        return $this->searchBuilder->apply($query, $term, $columns, $mode, [
            'strategy' => $strategy,
            'ids' => [],
            'reason' => 'explicit',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    private function currentLagSeconds(string $indexName): ?float
    {
        if ($this->changes === null) {
            return null;
        }

        $syncCfg = is_array($this->config['sync'] ?? null) ? $this->config['sync'] : [];
        if (($syncCfg['driver'] ?? 'manual') !== 'outbox') {
            return null;
        }

        if (! Schema::hasTable(ChangeRepository::TABLE)) {
            return null;
        }

        return $this->changes->lagSeconds($indexName);
    }
}
