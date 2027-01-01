<?php

declare(strict_types=1);

namespace DevRavik\FastSearch;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Console\BenchmarkCommand;
use DevRavik\FastSearch\Console\CompactCommand;
use DevRavik\FastSearch\Console\DoctorCommand;
use DevRavik\FastSearch\Console\DropCommand;
use DevRavik\FastSearch\Console\IndexCommand;
use DevRavik\FastSearch\Console\InstallCommand;
use DevRavik\FastSearch\Console\ReindexCommand;
use DevRavik\FastSearch\Console\StartCommand;
use DevRavik\FastSearch\Console\StatsCommand;
use DevRavik\FastSearch\Console\StatusCommand;
use DevRavik\FastSearch\Console\StopCommand;
use DevRavik\FastSearch\Console\SyncCommand;
use DevRavik\FastSearch\Console\VerifyCommand;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Indexing\DocumentMapper;
use DevRavik\FastSearch\Indexing\IndexBuilder;
use DevRavik\FastSearch\Indexing\IndexManager;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use DevRavik\FastSearch\Query\CandidateResolver;
use DevRavik\FastSearch\Query\QueryPlanner;
use DevRavik\FastSearch\Query\SearchBuilder;
use DevRavik\FastSearch\Scout\FastSearchScoutEngine;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use DevRavik\FastSearch\Scout\ScoutQueryMapper;
use DevRavik\FastSearch\Support\BinaryVerifier;
use DevRavik\FastSearch\Synchronization\ChangeRepository;
use DevRavik\FastSearch\Synchronization\ModelObserver;
use DevRavik\FastSearch\Synchronization\SyncWorker;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Laravel\Scout\EngineManager;

final class FastSearchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fastsearch.php', 'fastsearch');

        $this->app->singleton(SocketConnection::class, function (Application $app): SocketConnection {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $config */
            $config = $configRepo->get('fastsearch', []);
            $socket = is_string($config['socket'] ?? null) ? $config['socket'] : '';
            $timeoutMs = is_int($config['query_timeout_ms'] ?? null) ? $config['query_timeout_ms'] : 100;

            return new SocketConnection($socket, $timeoutMs);
        });

        $this->app->singleton(EngineInterface::class, function (Application $app): EngineInterface {
            return new SocketEngine($app->make(SocketConnection::class));
        });

        $this->app->singleton(EngineLifecycle::class, function (Application $app): EngineLifecycle {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $config */
            $config = $configRepo->get('fastsearch', []);
            $binary = is_string($config['binary'] ?? null) ? $config['binary'] : '';
            $socket = is_string($config['socket'] ?? null) ? $config['socket'] : '';
            $indexPath = is_string($config['index_path'] ?? null) ? $config['index_path'] : '';
            $timeoutMs = is_int($config['query_timeout_ms'] ?? null) ? $config['query_timeout_ms'] : 100;
            $memoryBudgetMb = is_int($config['memory_budget_mb'] ?? null) ? $config['memory_budget_mb'] : 128;
            $mergeFanIn = is_int($config['merge_fan_in'] ?? null) ? $config['merge_fan_in'] : 16;
            $maxTempMb = is_int($config['max_temp_mb'] ?? null) ? $config['max_temp_mb'] : 0;

            return new EngineLifecycle($binary, $socket, $indexPath, null, null, $timeoutMs, $memoryBudgetMb, $mergeFanIn, $maxTempMb);
        });

        $this->app->singleton(ModelRegistry::class, function (Application $app): ModelRegistry {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<int, string> $models */
            $models = $configRepo->get('fastsearch.models', []);

            return new ModelRegistry($models);
        });

        $this->app->singleton(DocumentMapper::class, function (Application $app): DocumentMapper {
            return new DocumentMapper($app->make(ModelRegistry::class));
        });

        $this->app->singleton(IndexBuilder::class, function (Application $app): IndexBuilder {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            $batchSize = (int) $configRepo->get('fastsearch.index_batch_size', 1000);

            return new IndexBuilder(
                $app->make(EngineInterface::class),
                $app->make(ModelRegistry::class),
                $app->make(DocumentMapper::class),
                $batchSize
            );
        });

        $this->app->singleton(IndexManager::class, function (Application $app): IndexManager {
            return new IndexManager(
                $app->make(EngineInterface::class),
                $app->make(ModelRegistry::class),
                $app->make(IndexBuilder::class)
            );
        });

        $this->app->singleton(QueryPlanner::class, function (Application $app): QueryPlanner {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $config */
            $config = $configRepo->get('fastsearch', []);

            return new QueryPlanner($config);
        });

        $this->app->singleton(CandidateResolver::class, function (Application $app): CandidateResolver {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $config */
            $config = $configRepo->get('fastsearch', []);

            return new CandidateResolver(
                $app->make(EngineInterface::class),
                $app->make(QueryPlanner::class),
                $config
            );
        });

        $this->app->singleton(SearchBuilder::class, static fn (): SearchBuilder => new SearchBuilder);
        $this->app->singleton(BinaryVerifier::class, static fn (): BinaryVerifier => new BinaryVerifier);

        $this->app->singleton(ChangeRepository::class, function (Application $app): ChangeRepository {
            /** @var DatabaseManager $db */
            $db = $app->make('db');

            return new ChangeRepository($db->connection());
        });

        $this->app->singleton(ModelObserver::class, function (Application $app): ModelObserver {
            return new ModelObserver(
                $app->make(ChangeRepository::class),
                $app->make(ModelRegistry::class)
            );
        });

        $this->app->singleton(SyncWorker::class, function (Application $app): SyncWorker {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            $maxAttempts = (int) $configRepo->get('fastsearch.sync.max_attempts', 5);

            return new SyncWorker(
                $app->make(ChangeRepository::class),
                $app->make(EngineInterface::class),
                $app->make(ModelRegistry::class),
                $app->make(DocumentMapper::class),
                $maxAttempts
            );
        });

        $this->app->singleton(FastSearchManager::class, function (Application $app): FastSearchManager {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $config */
            $config = $configRepo->get('fastsearch', []);

            return new FastSearchManager(
                $app->make(EngineInterface::class),
                $app->make(ModelRegistry::class),
                $app->make(IndexManager::class),
                $app->make(CandidateResolver::class),
                $app->make(SearchBuilder::class),
                $app->make(EngineLifecycle::class),
                $app->make(ChangeRepository::class),
                $config
            );
        });

        $this->app->singleton(ScoutIndexSettings::class, function (Application $app): ScoutIndexSettings {
            /** @var ConfigRepository $configRepo */
            $configRepo = $app->make('config');
            /** @var array<string, mixed> $scoutConfig */
            $scoutConfig = $configRepo->get('scout', []);

            return new ScoutIndexSettings($scoutConfig);
        });

        $this->app->singleton(ScoutModelMapper::class, static function (Application $app): ScoutModelMapper {
            return new ScoutModelMapper($app->make(ScoutIndexSettings::class));
        });

        $this->app->singleton(ScoutQueryMapper::class, static fn (): ScoutQueryMapper => new ScoutQueryMapper);

        $this->app->singleton(FastSearchScoutEngine::class, static function (Application $app): FastSearchScoutEngine {
            return new FastSearchScoutEngine(
                $app->make(EngineInterface::class),
                $app->make(ScoutIndexSettings::class),
                $app->make(ScoutModelMapper::class),
                $app->make(ScoutQueryMapper::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/fastsearch.php' => config_path('fastsearch.php'),
            ], 'fastsearch-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'fastsearch-migrations');

            $this->commands([
                IndexCommand::class,
                InstallCommand::class,
                ReindexCommand::class,
                DropCommand::class,
                StatusCommand::class,
                StatsCommand::class,
                BenchmarkCommand::class,
                CompactCommand::class,
                VerifyCommand::class,
                SyncCommand::class,
                StartCommand::class,
                StopCommand::class,
                DoctorCommand::class,
            ]);
        }

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (class_exists('Laravel\Scout\EngineManager')) {
            $app = $this->app;
            /** @var EngineManager $engineManager */
            $engineManager = $app->make('Laravel\Scout\EngineManager');
            $engineManager->extend('fastsearch', fn (): FastSearchScoutEngine => $app->make(FastSearchScoutEngine::class));
        }
    }
}
