<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../generators/DatasetGenerator.php';

use DevRavik\FastSearch\Benchmarks\Generators\DatasetGenerator;
use DevRavik\FastSearch\Concerns\FastSearchable;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Facades\FastSearch;
use DevRavik\FastSearch\FastSearchServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\ScoutServiceProvider;
use Laravel\Scout\Searchable;
use Orchestra\Testbench\Concerns\CreatesApplication;

final class M16BenchmarkApp
{
    use CreatesApplication;

    public function __construct(private readonly string $socketPath, private readonly string $sqlitePath) {}

    public function boot(): Application
    {
        $app = $this->createApplication();
        $app->register(ScoutServiceProvider::class);
        $app->register(FastSearchServiceProvider::class);

        $app['config']->set('database.default', 'bench');
        $app['config']->set('database.connections.bench', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
            'prefix' => '',
        ]);

        $app['config']->set('fastsearch.engine.driver', 'socket');
        $app['config']->set('fastsearch.engine.socket.path', $this->socketPath);
        $app['config']->set('fastsearch.search.policy', 'native');

        $app['config']->set('scout.driver', 'fastsearch');
        $app['config']->set('scout.queue', false);
        $app['config']->set('scout.fastsearch.index-settings.products', [
            'filterableAttributes' => [
                'category_id' => 'integer',
                'status' => 'string',
                'price' => 'integer',
            ],
            'sortableAttributes' => [
                'price' => 'integer',
            ],
            'storedAttributes' => ['id', 'name', 'sku', 'category_id', 'status', 'price'],
        ]);

        $app->singleton(EngineInterface::class, fn (): EngineInterface => new SocketEngine(
            new SocketConnection($this->socketPath, 60000)
        ));

        return $app;
    }
}

class M16FastSearchProduct extends Model
{
    use FastSearchable;

    protected $table = 'bench_products';

    protected $guarded = [];

    public function fastSearchIndexName(): string
    {
        return 'products';
    }

    /**
     * @return array<string, mixed>
     */
    public function fastSearchConfiguration(): array
    {
        return [
            'searchable' => ['name', 'sku', 'description'],
            'filterable' => [
                'category_id' => 'integer',
                'status' => 'string',
                'price' => 'integer',
            ],
            'sortable' => [
                'price' => 'integer',
            ],
        ];
    }
}

class M16ScoutProduct extends Model
{
    use Searchable;

    protected $table = 'bench_products';

    protected $guarded = [];

    public function searchableAs(): string
    {
        return 'products';
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sku' => $this->sku,
            'description' => $this->description,
            'category_id' => $this->category_id,
            'status' => $this->status,
            'price' => $this->price,
        ];
    }
}

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary) || ! is_executable($binary)) {
    fwrite(STDERR, "Missing fastsearchd binary at {$binary}\n");
    exit(1);
}

$docsCount = (int) (getenv('BENCH_DOCS') ?: 50000);
$iterations = (int) (getenv('BENCH_ITERATIONS') ?: 50);
$warmup = (int) (getenv('BENCH_WARMUP') ?: 5);
$outputPath = getenv('BENCH_OUTPUT') ?: __DIR__.'/../results/m16_matrix.json';

$tempDir = sys_get_temp_dir().'/fastsearch-m16-bench-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
$sqlitePath = $tempDir.'/bench.sqlite';
mkdir($indexPath, 0700, true);
touch($sqlitePath);

$proc = proc_open(
    [$binary, '--socket', $socketPath, '--index-path', $indexPath, '--memory-budget-mb', '128'],
    [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
    $pipes
);
if (! is_resource($proc)) {
    fwrite(STDERR, "Failed to start fastsearchd\n");
    exit(1);
}
fclose($pipes[0]);

$deadline = microtime(true) + 5.0;
while (! file_exists($socketPath) && microtime(true) < $deadline) {
    usleep(10000);
}

$cleanup = static function () use ($proc, $socketPath, $tempDir): void {
    if (file_exists($socketPath)) {
        try {
            (new SocketConnection($socketPath, 2000))->send(['op' => 'shutdown']);
        } catch (Throwable) {
        }
    }
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (is_dir($tempDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($tempDir);
    }
};
register_shutdown_function($cleanup);

$app = (new M16BenchmarkApp($socketPath, $sqlitePath))->boot();

Schema::create('bench_products', function (Blueprint $table): void {
    $table->id();
    $table->string('name');
    $table->string('sku');
    $table->text('description');
    $table->integer('category_id')->index();
    $table->string('status', 32)->index();
    $table->integer('price')->index();
    $table->timestamps();
});

DB::statement('CREATE VIRTUAL TABLE bench_products_fts USING fts5(name, sku, description, content=bench_products, content_rowid=id)');

/** @var EngineInterface $engine */
$engine = $app->make(EngineInterface::class);
$gen = new DatasetGenerator($docsCount);
$now = date('Y-m-d H:i:s');
$filterSchema = ['category_id' => 'integer', 'status' => 'string', 'price' => 'integer'];
$sortSchema = ['price' => 'integer'];

$seedStart = hrtime(true);
$nativeBatch = [];
$sqlRows = [];

foreach ($gen->batches(1000) as $batch) {
    foreach ($batch as $doc) {
        $id = (int) $doc['id'];
        $categoryId = ($id % 20) + 1;
        $status = ($id % 5 === 0) ? 'inactive' : 'active';
        $price = 100 + (($id * 37) % 2000);

        $sqlRows[] = [
            'id' => $id,
            'name' => $doc['fields']['name'],
            'sku' => $doc['fields']['sku'],
            'description' => $doc['fields']['description'],
            'category_id' => $categoryId,
            'status' => $status,
            'price' => $price,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $nativeBatch[] = [
            'id' => (string) $id,
            'fields' => [
                'name' => $doc['fields']['name'],
                'sku' => $doc['fields']['sku'],
                'description' => $doc['fields']['description'],
            ],
            'filters' => [
                'category_id' => $categoryId,
                'status' => $status,
                'price' => $price,
            ],
            'sorts' => [
                'price' => $price,
            ],
            'stored' => [
                'id' => $id,
                'name' => $doc['fields']['name'],
                'sku' => $doc['fields']['sku'],
                'category_id' => $categoryId,
                'status' => $status,
                'price' => $price,
            ],
        ];
    }

    DB::table('bench_products')->insert($sqlRows);
    $engine->indexBatch('products', $nativeBatch, $filterSchema, $sortSchema);
    $sqlRows = [];
    $nativeBatch = [];
}

DB::statement("INSERT INTO bench_products_fts(bench_products_fts) VALUES('rebuild')");
$engine->commit('products');
$seedElapsedMs = (hrtime(true) - $seedStart) / 1e6;

$percentile = static function (array $values, float $p): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

$measure = static function (string $workload, string $engineName, callable $fn) use ($warmup, $iterations, $percentile): array {
    for ($i = 0; $i < $warmup; $i++) {
        $fn();
    }

    DB::enableQueryLog();
    DB::flushQueryLog();
    $sample = $fn();
    $sqlQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    $latencies = [];
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $fn();
        $latencies[] = (hrtime(true) - $t0) / 1e6;
    }

    return [
        'workload' => $workload,
        'engine' => $engineName,
        'p50_ms' => $percentile($latencies, 0.50),
        'p95_ms' => $percentile($latencies, 0.95),
        'p99_ms' => $percentile($latencies, 0.99),
        'total_hits' => $sample['total'],
        'sql_queries_per_search' => $sqlQueries,
    ];
};

$matrix = [];

// 1. Exact SKU lookup
$matrix[] = $measure('exact', 'sqlite_like', static function (): array {
    $res = DB::table('bench_products')->where('sku', 'like', '%apl-ip16-1337%')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('exact', 'mode_a_eloquent_fastsearch', static function (): array {
    $res = M16FastSearchProduct::fastSearch('apl-ip16-1337', null, 'exact')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('exact', 'mode_c_direct_native', static function (): array {
    $res = FastSearch::index('products')->search('apl-ip16-1337', null, 'exact')->paginate(20);

    return ['total' => $res->total()];
});

// 2. Prefix search
$matrix[] = $measure('prefix', 'sqlite_like', static function (): array {
    $res = DB::table('bench_products')->where('description', 'like', 'wireles%')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('prefix', 'mode_a_eloquent_fastsearch', static function (): array {
    $res = M16FastSearchProduct::fastSearch('wireles', null, 'prefix')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('prefix', 'mode_c_direct_native', static function (): array {
    $res = FastSearch::index('products')->search('wireles', null, 'prefix')->paginate(20);

    return ['total' => $res->total()];
});

// 3. Contains search
$matrix[] = $measure('contains', 'sqlite_like', static function (): array {
    $res = DB::table('bench_products')
        ->where(static function ($q): void {
            $q->where('name', 'like', '%wireless%')
                ->orWhere('sku', 'like', '%wireless%')
                ->orWhere('description', 'like', '%wireless%');
        })->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('contains', 'sqlite_fts5', static function (): array {
    $res = DB::table('bench_products')
        ->join('bench_products_fts', 'bench_products.id', '=', 'bench_products_fts.rowid')
        ->whereRaw('bench_products_fts MATCH ?', ['wireless'])
        ->select('bench_products.*')
        ->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('contains', 'mode_a_eloquent_fastsearch', static function (): array {
    $res = M16FastSearchProduct::fastSearch('wireless')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('contains', 'mode_b_laravel_scout', static function (): array {
    $res = M16ScoutProduct::search('wireless')->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('contains', 'mode_c_direct_native', static function (): array {
    $res = FastSearch::index('products')->search('wireless')->paginate(20);

    return ['total' => $res->total()];
});

// 4. Fuzzy search (typo tolerance, distance=1)
$matrix[] = $measure('fuzzy_d1', 'native_fuzzy', static function () use ($engine): array {
    $res = $engine->fuzzy('products', 'iphoen', ['name', 'sku', 'description'], 1, 50);

    return ['total' => $res['total_candidates']];
});

// 5. Filtered + Sorted + Paginated
$matrix[] = $measure('filtered_sorted_paginated', 'sqlite_like', static function (): array {
    $res = DB::table('bench_products')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->where(static function ($q): void {
            $q->where('name', 'like', '%wireless%')
                ->orWhere('sku', 'like', '%wireless%')
                ->orWhere('description', 'like', '%wireless%');
        })
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('filtered_sorted_paginated', 'mode_a_eloquent_fastsearch', static function (): array {
    $res = M16FastSearchProduct::fastSearch('wireless')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('filtered_sorted_paginated', 'mode_b_laravel_scout', static function (): array {
    $res = M16ScoutProduct::search('wireless')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});
$matrix[] = $measure('filtered_sorted_paginated', 'mode_c_direct_native', static function (): array {
    $res = FastSearch::index('products')
        ->search('wireless')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});

// 6. Faceted search
$matrix[] = $measure('faceted_search', 'mode_c_direct_native', static function (): array {
    $res = FastSearch::index('products')
        ->search('wireless')
        ->where('category_id', 10)
        ->facets(['category_id', 'status'])
        ->paginate(20);

    return ['total' => $res->total()];
});

$procStatus = proc_get_status($proc);
$pid = (int) ($procStatus['pid'] ?? 0);
$statusText = $pid > 0 ? (@file_get_contents("/proc/{$pid}/status") ?: '') : '';
$vmRssKb = preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $statusText, $m) === 1 ? (int) $m[1] : null;
$rssAnonKb = preg_match('/^RssAnon:\s+(\d+)\s+kB$/m', $statusText, $m2) === 1 ? (int) $m2[1] : null;

$indexBytes = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($indexPath, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f instanceof SplFileInfo && $f->isFile()) {
        $indexBytes += $f->getSize();
    }
}

$cpuModel = trim((string) shell_exec("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2 || echo unknown"));
$bloodVersion = trim((string) shell_exec('~/.blood/bin/blood --version 2>/dev/null || echo unknown'));
$sqliteVersion = (string) DB::selectOne('select sqlite_version() as v')->v;

$report = [
    'benchmark' => 'M16 Competitive Application Workload Matrix (FS-103, FS-104, FS-105)',
    'timestamp' => date(DATE_ATOM),
    'environment' => [
        'cpu' => $cpuModel,
        'cores' => (int) trim((string) shell_exec('nproc || echo 1')),
        'php_version' => PHP_VERSION,
        'laravel_version' => Application::VERSION,
        'blood_version' => $bloodVersion,
        'sqlite_version' => $sqliteVersion,
        'docs' => $docsCount,
        'warmup' => $warmup,
        'iterations' => $iterations,
        'seed_elapsed_ms' => round($seedElapsedMs, 2),
        'native_index_bytes' => $indexBytes,
        'daemon_vm_rss_kb' => $vmRssKb,
        'daemon_rss_anon_kb' => $rssAnonKb,
        'not_installed_external_engines' => ['meilisearch', 'typesense', 'oracle_mysql_8'],
    ],
    'matrix' => $matrix,
];

@mkdir(dirname($outputPath), 0755, true);
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
