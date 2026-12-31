<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary) || ! is_executable($binary)) {
    fwrite(STDERR, "Missing fastsearchd binary at {$binary}\n");
    exit(1);
}

$docCount = (int) (getenv('BENCH_DOCS') ?: 10000);
$iterations = (int) (getenv('BENCH_ITERS') ?: 100);

$tempDir = sys_get_temp_dir().'/fastsearch-bench-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$brands = ['Acme', 'Nordic', 'Helios', 'Vanguard', 'Vertex', 'Apex', 'Solstice', 'Nimbus', 'Meridian', 'Quasar'];
$categories = ['Widget', 'Gadget', 'Sensor', 'Router', 'Keyboard', 'Monitor', 'Speaker', 'Charger', 'Adapter', 'Scanner'];

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, description TEXT, sku TEXT)');
$stmt = $pdo->prepare('INSERT INTO products (id, name, description, sku) VALUES (?, ?, ?, ?)');

$docs = [];
$pdo->beginTransaction();
for ($i = 1; $i <= $docCount; $i++) {
    $brand = $brands[$i % count($brands)];
    $cat = $categories[intdiv($i, 3) % count($categories)];
    if ($i === 1337 || $i === 4242 || $i === 8888) {
        $name = "Apple iPhone 16 Pro Edition {$i}";
        $desc = 'Titanium flagship smartphone with OLED display';
        $sku = "APL-IP16-{$i}";
    } else {
        $name = "{$brand} {$cat} Series {$i}";
        $desc = "Reliable hardware unit number {$i} for everyday workloads";
        $sku = sprintf('SKU-%06d', $i);
    }
    $stmt->execute([$i, $name, $desc, $sku]);
    $docs[] = [
        'id' => (string) $i,
        'fields' => ['name' => $name, 'description' => $desc, 'sku' => $sku],
    ];
}
$pdo->commit();

$proc = proc_open(
    [$binary, '--socket', $socketPath, '--index-path', $indexPath],
    [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
    $pipes
);
if (! is_resource($proc)) {
    fwrite(STDERR, "Failed to start fastsearchd\n");
    exit(1);
}
fclose($pipes[0]);

$deadline = microtime(true) + 3.0;
while (! file_exists($socketPath) && microtime(true) < $deadline) {
    usleep(10000);
}

$status = proc_get_status($proc);
$pid = $status['pid'];
$engine = new SocketEngine(new SocketConnection($socketPath, 5000));

// Index in batches of 1000
$tIndex0 = hrtime(true);
foreach (array_chunk($docs, 1000) as $chunk) {
    $engine->indexBatch('products', $chunk);
}
$engine->commit('products');
$indexMs = (hrtime(true) - $tIndex0) / 1e6;

$segmentBytes = 0;
$manifestFile = $indexPath.'/products.manifest.json';
if (is_file($manifestFile)) {
    $manifest = json_decode((string) file_get_contents($manifestFile), true);
    if (is_array($manifest) && is_int($manifest['segment_bytes'] ?? null)) {
        $segmentBytes = $manifest['segment_bytes'];
    }
} elseif (is_file($indexPath.'/products.fss')) {
    $segmentBytes = (int) filesize($indexPath.'/products.fss');
}

$rssKb = null;
$procStatus = @file_get_contents("/proc/{$pid}/status");
if (is_string($procStatus) && preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $procStatus, $m) === 1) {
    $rssKb = (int) $m[1];
}

// Verify exact parity before timing
$queries = ['iphone', 'titanium', 'apl-ip16-4242', 'meridian'];
$parity = [];
$sqlStmt = $pdo->prepare('SELECT CAST(id AS TEXT) FROM products WHERE name LIKE ? OR description LIKE ? OR sku LIKE ? ORDER BY id');

foreach ($queries as $q) {
    $like = "%{$q}%";
    $sqlStmt->execute([$like, $like, $like]);
    $sqlIds = $sqlStmt->fetchAll(PDO::FETCH_COLUMN);
    sort($sqlIds, SORT_NATURAL);

    $res = $engine->search('products', $q, 'contains', ['name', 'description', 'sku'], min(50000, max(5000, $docCount)));
    $fsIds = $res['ids'];
    sort($fsIds, SORT_NATURAL);

    $parity[$q] = ($sqlIds === $fsIds);
    if (! $parity[$q]) {
        fwrite(STDERR, "Parity mismatch for {$q}: sql=".count($sqlIds).' fs='.count($fsIds)."\n");
    }
}

$percentile = static function (array $values, float $p): float {
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

// Selective substring benchmark: 'iphone' (3 hits out of $docCount)
$term = 'iphone';
$like = "%{$term}%";
$sqlLatencies = [];
for ($i = 0; $i < $iterations; $i++) {
    $t0 = hrtime(true);
    $sqlStmt->execute([$like, $like, $like]);
    $sqlStmt->fetchAll(PDO::FETCH_COLUMN);
    $sqlLatencies[] = (hrtime(true) - $t0) / 1e6;
}

$fsEndToEnd = [];
$fsNative = [];
for ($i = 0; $i < $iterations; $i++) {
    $t0 = hrtime(true);
    $r = $engine->search('products', $term, 'contains', ['name', 'description', 'sku'], 5000);
    $fsEndToEnd[] = (hrtime(true) - $t0) / 1e6;
    $fsNative[] = ($r['latency_us'] ?? 0) / 1000.0;
}

$report = [
    'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    'dataset_docs' => $docCount,
    'iterations' => $iterations,
    'query' => $term,
    'php_version' => PHP_VERSION,
    'index_time_ms' => round($indexMs, 2),
    'docs_per_sec' => round($docCount / max(0.001, $indexMs / 1000.0), 1),
    'segment_bytes' => $segmentBytes,
    'daemon_rss_kb' => $rssKb,
    'parity_ok' => ! in_array(false, $parity, true),
    'parity' => $parity,
    'sqlite_like_p50_ms' => $percentile($sqlLatencies, 0.50),
    'sqlite_like_p95_ms' => $percentile($sqlLatencies, 0.95),
    'fastsearch_ipc_p50_ms' => $percentile($fsEndToEnd, 0.50),
    'fastsearch_ipc_p95_ms' => $percentile($fsEndToEnd, 0.95),
    'fastsearch_native_p50_ms' => $percentile($fsNative, 0.50),
    'fastsearch_native_p95_ms' => $percentile($fsNative, 0.95),
    'speedup_ipc_vs_sqlite_p50' => round($percentile($sqlLatencies, 0.50) / max(0.001, $percentile($fsEndToEnd, 0.50)), 2),
];

try {
    (new SocketConnection($socketPath, 500))->send(['op' => 'shutdown', 'payload' => []]);
} catch (Throwable $e) {
}
usleep(50000);
$st = proc_get_status($proc);
if ($st['running']) {
    proc_terminate($proc, 15);
}
proc_close($proc);

foreach (glob($indexPath.'/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($indexPath);
foreach (glob($tempDir.'/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tempDir);

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents(__DIR__.'/../results/m01_latest.json', $json);
echo $json;
