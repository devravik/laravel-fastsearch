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

final class M18BenchApp
{
    use CreatesApplication;

    public function __construct(private readonly string $socketPath) {}

    public function boot(): Application
    {
        $app = $this->createApplication();
        $app->register(ScoutServiceProvider::class);
        $app->register(FastSearchServiceProvider::class);

        $app['config']->set('database.default', 'mysql_bench');
        $app['config']->set('database.connections.mysql_bench', [
            'driver' => 'mysql',
            'host' => getenv('FASTSEARCH_MYSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('FASTSEARCH_MYSQL_PORT') ?: 33084),
            'database' => getenv('FASTSEARCH_MYSQL_DATABASE') ?: 'fastsearch_test',
            'username' => getenv('FASTSEARCH_MYSQL_USERNAME') ?: 'fastsearch',
            'password' => getenv('FASTSEARCH_MYSQL_PASSWORD') ?: 'fastsearch_secret',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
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

class M18FastSearchProduct extends Model
{
    use FastSearchable;

    protected $table = 'm18_products';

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

class M18ScoutProduct extends Model
{
    use Searchable;

    protected $table = 'm18_products';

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
$outputPath = getenv('BENCH_OUTPUT') ?: __DIR__.'/../results/m18_competitors.json';

$meiliUrl = getenv('MEILI_URL') ?: 'http://127.0.0.1:7700';
$meiliKey = getenv('MEILI_KEY') ?: 'fastsearch-meili-key';
$typesenseUrl = getenv('TYPESENSE_URL') ?: 'http://127.0.0.1:8108';
$typesenseKey = getenv('TYPESENSE_KEY') ?: 'fastsearch-typesense-key';

$tempDir = sys_get_temp_dir().'/fastsearch-m18-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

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

$httpReq = static function (CurlHandle $ch, string $method, string $url, array $headers, ?string $body = null): array {
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    } else {
        curl_setopt($ch, CURLOPT_POSTFIELDS, null);
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false) {
        throw new RuntimeException('HTTP request failed: '.curl_error($ch));
    }

    return ['status' => $code, 'body' => json_decode((string) $raw, true)];
};

$meiliCh = curl_init();
$tsCh = curl_init();
$meiliHeaders = ["Authorization: Bearer {$meiliKey}", 'Content-Type: application/json'];
$tsHeaders = ["X-TYPESENSE-API-KEY: {$typesenseKey}", 'Content-Type: application/json'];

// Reset Meilisearch index
$httpReq($meiliCh, 'DELETE', "{$meiliUrl}/indexes/products", $meiliHeaders);
usleep(100000);
$httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes", $meiliHeaders, json_encode(['uid' => 'products', 'primaryKey' => 'id']));
$httpReq($meiliCh, 'PATCH', "{$meiliUrl}/indexes/products/settings", $meiliHeaders, json_encode([
    'searchableAttributes' => ['name', 'sku', 'description'],
    'filterableAttributes' => ['category_id', 'status', 'price'],
    'sortableAttributes' => ['price'],
]));

// Reset Typesense collection
$httpReq($tsCh, 'DELETE', "{$typesenseUrl}/collections/products", $tsHeaders);
$httpReq($tsCh, 'POST', "{$typesenseUrl}/collections", $tsHeaders, json_encode([
    'name' => 'products',
    'fields' => [
        ['name' => 'id', 'type' => 'string'],
        ['name' => 'name', 'type' => 'string'],
        ['name' => 'sku', 'type' => 'string'],
        ['name' => 'description', 'type' => 'string'],
        ['name' => 'category_id', 'type' => 'int32', 'facet' => true],
        ['name' => 'status', 'type' => 'string', 'facet' => true],
        ['name' => 'price', 'type' => 'int32'],
    ],
    'default_sorting_field' => 'price',
]));

$app = (new M18BenchApp($socketPath))->boot();

Schema::dropIfExists('m18_products');
Schema::create('m18_products', function (Blueprint $table): void {
    $table->id();
    $table->string('name');
    $table->string('sku');
    $table->text('description');
    $table->integer('category_id')->index();
    $table->string('status', 32)->index();
    $table->integer('price')->index();
    $table->timestamps();
    $table->fullText(['name', 'sku', 'description'], 'm18_products_fulltext');
});

/** @var EngineInterface $engine */
$engine = $app->make(EngineInterface::class);
$gen = new DatasetGenerator($docsCount);
$now = date('Y-m-d H:i:s');
$filterSchema = ['category_id' => 'integer', 'status' => 'string', 'price' => 'integer'];
$sortSchema = ['price' => 'integer'];

$indexingStats = [
    'mysql_ms' => 0.0,
    'fastsearch_ms' => 0.0,
    'meilisearch_ms' => 0.0,
    'typesense_ms' => 0.0,
];

$lastMeiliTaskUid = null;
$tMeiliStart = null;

foreach ($gen->batches(2000) as $batch) {
    $sqlRows = [];
    $nativeBatch = [];
    $meiliBatch = [];
    $tsLines = [];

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
            'fields' => $doc['fields'],
            'filters' => ['category_id' => $categoryId, 'status' => $status, 'price' => $price],
            'sorts' => ['price' => $price],
            'stored' => [
                'id' => $id,
                'name' => $doc['fields']['name'],
                'sku' => $doc['fields']['sku'],
                'category_id' => $categoryId,
                'status' => $status,
                'price' => $price,
            ],
        ];

        $meiliDoc = [
            'id' => $id,
            'name' => $doc['fields']['name'],
            'sku' => $doc['fields']['sku'],
            'description' => $doc['fields']['description'],
            'category_id' => $categoryId,
            'status' => $status,
            'price' => $price,
        ];
        $meiliBatch[] = $meiliDoc;

        $meiliDoc['id'] = (string) $id;
        $tsLines[] = json_encode($meiliDoc);
    }

    $t0 = hrtime(true);
    DB::table('m18_products')->insert($sqlRows);
    $indexingStats['mysql_ms'] += (hrtime(true) - $t0) / 1e6;

    $t1 = hrtime(true);
    // Split into 1000-doc native batches to respect MAX_BATCH_DOCS
    foreach (array_chunk($nativeBatch, 1000) as $chunk) {
        $engine->indexBatch('products', $chunk, $filterSchema, $sortSchema);
    }
    $indexingStats['fastsearch_ms'] += (hrtime(true) - $t1) / 1e6;

    if ($tMeiliStart === null) {
        $tMeiliStart = hrtime(true);
    }
    $mRes = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/documents", $meiliHeaders, json_encode($meiliBatch));
    $lastMeiliTaskUid = $mRes['body']['taskUid'] ?? null;

    $t3 = hrtime(true);
    $httpReq($tsCh, 'POST', "{$typesenseUrl}/collections/products/documents/import?action=upsert", $tsHeaders, implode("\n", $tsLines));
    $indexingStats['typesense_ms'] += (hrtime(true) - $t3) / 1e6;
}

$tCommit0 = hrtime(true);
$engine->commit('products');
$indexingStats['fastsearch_ms'] += (hrtime(true) - $tCommit0) / 1e6;

// Wait for Meilisearch indexing tasks to complete
if ($lastMeiliTaskUid !== null) {
    while (true) {
        $tInfo = $httpReq($meiliCh, 'GET', "{$meiliUrl}/tasks/{$lastMeiliTaskUid}", $meiliHeaders);
        if (($tInfo['body']['status'] ?? '') === 'succeeded') {
            break;
        }
        usleep(50000);
    }
}
$indexingStats['meilisearch_ms'] = (hrtime(true) - ($tMeiliStart ?? hrtime(true))) / 1e6;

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
    $sample = $fn();
    $latencies = [];
    $tAll = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $fn();
        $latencies[] = (hrtime(true) - $t0) / 1e6;
    }
    $totalSec = max(0.0001, (hrtime(true) - $tAll) / 1e9);

    return [
        'workload' => $workload,
        'engine' => $engineName,
        'p50_ms' => $percentile($latencies, 0.50),
        'p95_ms' => $percentile($latencies, 0.95),
        'p99_ms' => $percentile($latencies, 0.99),
        'qps' => round($iterations / $totalSec, 1),
        'total_hits' => $sample['total'],
    ];
};

$matrix = [];

// 1. Filtered + Sorted + Paginated (wireless, category_id=10, status=active, orderBy price asc, limit 20)
$matrix[] = $measure('filtered_sorted_paginated', 'mysql_like', static function (): array {
    $res = DB::table('m18_products')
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

$matrix[] = $measure('filtered_sorted_paginated', 'mysql_fulltext', static function (): array {
    $res = DB::table('m18_products')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->whereRaw('MATCH(name, sku, description) AGAINST (? IN BOOLEAN MODE)', ['+wireless'])
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('filtered_sorted_paginated', 'meilisearch', static function () use ($httpReq, $meiliCh, $meiliUrl, $meiliHeaders): array {
    $res = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/search", $meiliHeaders, json_encode([
        'q' => 'wireless',
        'filter' => 'category_id = 10 AND status = "active"',
        'sort' => ['price:asc'],
        'limit' => 20,
    ]));

    return ['total' => $res['body']['estimatedTotalHits'] ?? count($res['body']['hits'] ?? [])];
});

$matrix[] = $measure('filtered_sorted_paginated', 'typesense', static function () use ($httpReq, $tsCh, $typesenseUrl, $tsHeaders): array {
    $q = http_build_query([
        'q' => 'wireless',
        'query_by' => 'name,sku,description',
        'filter_by' => 'category_id:=10 && status:=active',
        'sort_by' => 'price:asc',
        'per_page' => 20,
    ]);
    $res = $httpReq($tsCh, 'GET', "{$typesenseUrl}/collections/products/documents/search?{$q}", $tsHeaders);

    return ['total' => $res['body']['found'] ?? 0];
});

$matrix[] = $measure('filtered_sorted_paginated', 'fastsearch_mode_c', static function (): array {
    $res = FastSearch::index('products')
        ->search('wireless')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('filtered_sorted_paginated', 'fastsearch_mode_b_scout', static function (): array {
    $res = M18ScoutProduct::search('wireless')
        ->where('category_id', 10)
        ->where('status', 'active')
        ->orderBy('price', 'asc')
        ->paginate(20);

    return ['total' => $res->total()];
});

// 2. Faceted search (wireless, category_id=10, facets category_id & status)
$matrix[] = $measure('faceted_search', 'meilisearch', static function () use ($httpReq, $meiliCh, $meiliUrl, $meiliHeaders): array {
    $res = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/search", $meiliHeaders, json_encode([
        'q' => 'wireless',
        'filter' => 'category_id = 10',
        'facets' => ['category_id', 'status'],
        'limit' => 20,
    ]));

    return ['total' => $res['body']['estimatedTotalHits'] ?? 0];
});

$matrix[] = $measure('faceted_search', 'typesense', static function () use ($httpReq, $tsCh, $typesenseUrl, $tsHeaders): array {
    $q = http_build_query([
        'q' => 'wireless',
        'query_by' => 'name,sku,description',
        'filter_by' => 'category_id:=10',
        'facet_by' => 'category_id,status',
        'per_page' => 20,
    ]);
    $res = $httpReq($tsCh, 'GET', "{$typesenseUrl}/collections/products/documents/search?{$q}", $tsHeaders);

    return ['total' => $res['body']['found'] ?? 0];
});

$matrix[] = $measure('faceted_search', 'fastsearch_mode_c', static function (): array {
    $res = FastSearch::index('products')
        ->search('wireless')
        ->where('category_id', 10)
        ->facets(['category_id', 'status'])
        ->paginate(20);

    return ['total' => $res->total()];
});

// 3. Broad contains (wireless, 4,978 hits)
$matrix[] = $measure('broad_contains', 'mysql_fulltext', static function (): array {
    $res = DB::table('m18_products')
        ->whereRaw('MATCH(name, sku, description) AGAINST (? IN BOOLEAN MODE)', ['+wireless'])
        ->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('broad_contains', 'meilisearch', static function () use ($httpReq, $meiliCh, $meiliUrl, $meiliHeaders): array {
    $res = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/search", $meiliHeaders, json_encode([
        'q' => 'wireless',
        'limit' => 20,
    ]));

    return ['total' => $res['body']['estimatedTotalHits'] ?? 0];
});

$matrix[] = $measure('broad_contains', 'typesense', static function () use ($httpReq, $tsCh, $typesenseUrl, $tsHeaders): array {
    $q = http_build_query([
        'q' => 'wireless',
        'query_by' => 'name,sku,description',
        'per_page' => 20,
    ]);
    $res = $httpReq($tsCh, 'GET', "{$typesenseUrl}/collections/products/documents/search?{$q}", $tsHeaders);

    return ['total' => $res['body']['found'] ?? 0];
});

$matrix[] = $measure('broad_contains', 'fastsearch_mode_c', static function (): array {
    $res = FastSearch::index('products')->search('wireless')->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('broad_contains', 'fastsearch_mode_c_bounded', static function (): array {
    $res = FastSearch::index('products')->search('wireless')->countBounded(1000)->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('broad_contains', 'fastsearch_mode_c_page_only', static function (): array {
    $res = FastSearch::index('products')->search('wireless')->simplePaginate(20);

    return ['total' => $res->total()];
});

// 3b. Exact matching ('apl-ip16-1337')
$matrix[] = $measure('exact_match', 'mysql_like', static function (): array {
    $res = DB::table('m18_products')->where('sku', 'like', '%apl-ip16-1337%')->paginate(20);

    return ['total' => $res->total()];
});

$matrix[] = $measure('exact_match', 'meilisearch', static function () use ($httpReq, $meiliCh, $meiliUrl, $meiliHeaders): array {
    $res = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/search", $meiliHeaders, json_encode([
        'q' => 'apl-ip16-1337',
        'limit' => 20,
    ]));

    return ['total' => $res['body']['estimatedTotalHits'] ?? 0];
});

$matrix[] = $measure('exact_match', 'typesense', static function () use ($httpReq, $tsCh, $typesenseUrl, $tsHeaders): array {
    $q = http_build_query([
        'q' => 'apl-ip16-1337',
        'query_by' => 'name,sku,description',
        'per_page' => 20,
    ]);
    $res = $httpReq($tsCh, 'GET', "{$typesenseUrl}/collections/products/documents/search?{$q}", $tsHeaders);

    return ['total' => $res['body']['found'] ?? 0];
});

$matrix[] = $measure('exact_match', 'fastsearch_mode_c', static function (): array {
    $res = FastSearch::index('products')->search('apl-ip16-1337', null, 'exact')->paginate(20);

    return ['total' => $res->total()];
});

// 4. Typo tolerant fuzzy search ('iphoen')
$matrix[] = $measure('fuzzy_typo', 'meilisearch', static function () use ($httpReq, $meiliCh, $meiliUrl, $meiliHeaders): array {
    $res = $httpReq($meiliCh, 'POST', "{$meiliUrl}/indexes/products/search", $meiliHeaders, json_encode([
        'q' => 'iphoen',
        'limit' => 20,
    ]));

    return ['total' => $res['body']['estimatedTotalHits'] ?? 0];
});

$matrix[] = $measure('fuzzy_typo', 'typesense', static function () use ($httpReq, $tsCh, $typesenseUrl, $tsHeaders): array {
    $q = http_build_query([
        'q' => 'iphoen',
        'query_by' => 'name,sku,description',
        'per_page' => 20,
    ]);
    $res = $httpReq($tsCh, 'GET', "{$typesenseUrl}/collections/products/documents/search?{$q}", $tsHeaders);

    return ['total' => $res['body']['found'] ?? 0];
});

$matrix[] = $measure('fuzzy_typo', 'fastsearch_fuzzy', static function () use ($engine): array {
    $res = $engine->fuzzy('products', 'iphoen', ['name', 'sku', 'description'], 1, 50);

    return ['total' => $res['total_candidates']];
});

$dockerStats = trim((string) shell_exec('docker stats --no-stream --format "{{.Name}}: {{.MemUsage}}" fastsearch-bench-mysql84 fastsearch-bench-meilisearch fastsearch-bench-typesense 2>/dev/null || true'));
$procStatus = proc_get_status($proc);
$pid = (int) ($procStatus['pid'] ?? 0);
$statusText = $pid > 0 ? (@file_get_contents("/proc/{$pid}/status") ?: '') : '';
$vmRssKb = preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $statusText, $m) === 1 ? (int) $m[1] : null;
$rssAnonKb = preg_match('/^RssAnon:\s+(\d+)\s+kB$/m', $statusText, $m2) === 1 ? (int) $m2[1] : null;

$report = [
    'benchmark' => 'M18 Docker Competitor Comparison (MySQL 8.4.4, Meilisearch v1.12.8, Typesense 27.1, FastSearch)',
    'timestamp' => date(DATE_ATOM),
    'environment' => [
        'docs' => $docsCount,
        'iterations' => $iterations,
        'warmup' => $warmup,
        'versions' => [
            'mysql' => 'mysql:8.4.4',
            'meilisearch' => 'getmeili/meilisearch:v1.12.8',
            'typesense' => 'typesense/typesense:27.1',
            'php' => PHP_VERSION,
            'laravel' => Application::VERSION,
        ],
        'fastsearch_memory' => ['vm_rss_kb' => $vmRssKb, 'rss_anon_kb' => $rssAnonKb],
        'docker_memory' => explode("\n", $dockerStats),
    ],
    'indexing' => [
        'mysql_docs_per_sec' => round($docsCount / max(0.001, $indexingStats['mysql_ms'] / 1000), 1),
        'fastsearch_docs_per_sec' => round($docsCount / max(0.001, $indexingStats['fastsearch_ms'] / 1000), 1),
        'meilisearch_docs_per_sec' => round($docsCount / max(0.001, $indexingStats['meilisearch_ms'] / 1000), 1),
        'typesense_docs_per_sec' => round($docsCount / max(0.001, $indexingStats['typesense_ms'] / 1000), 1),
        'raw_ms' => array_map(static fn (float $v): float => round($v, 2), $indexingStats),
    ],
    'matrix' => $matrix,
];

@mkdir(dirname($outputPath), 0755, true);
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
