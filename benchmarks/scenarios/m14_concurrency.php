<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../generators/DatasetGenerator.php';

use DevRavik\FastSearch\Benchmarks\Generators\DatasetGenerator;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary) || ! is_executable($binary)) {
    fwrite(STDERR, "Missing fastsearchd binary at {$binary}\n");
    exit(1);
}

$baseDocs = (int) (getenv('BENCH_BASE_DOCS') ?: 100000);
$writeDocs = (int) (getenv('BENCH_WRITE_DOCS') ?: 200000);
$outputPath = getenv('BENCH_OUTPUT') ?: 'benchmarks/results/m14_concurrency.json';

$tempDir = sys_get_temp_dir().'/fastsearch-m14-bench-'.bin2hex(random_bytes(5));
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

$engine = new SocketEngine(new SocketConnection($socketPath, 60000));
$gen = new DatasetGenerator($baseDocs);
foreach ($gen->batches(1000) as $batch) {
    $engine->indexBatch('products', $batch);
}
$engine->commit('products');

$fields = ['name', 'email', 'sku', 'description'];
$percentile = static function (array $values, float $p): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

// 1. Idle baseline search latencies
$idleLatencies = [];
for ($i = 0; $i < 200; $i++) {
    $t0 = hrtime(true);
    $engine->search('products', 'iphone', 'contains', $fields, 5000);
    $idleLatencies[] = (hrtime(true) - $t0) / 1e6;
}

// 2. Search latencies DURING active indexing & commit of $writeDocs
$writerCode = sprintf(
    'require %s; require %s; '
    .'$e = new %s(new %s(%s, 120000)); '
    .'$g = new %s(%d); '
    .'foreach ($g->batches(1000) as $b) { $e->indexBatch("products", $b); } '
    .'$e->commit("products");',
    var_export(__DIR__.'/../../vendor/autoload.php', true),
    var_export(__DIR__.'/../generators/DatasetGenerator.php', true),
    SocketEngine::class,
    SocketConnection::class,
    var_export($socketPath, true),
    DatasetGenerator::class,
    $writeDocs,
);

$wProc = proc_open([PHP_BINARY, '-r', $writerCode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $wPipes);
fclose($wPipes[0]);

$duringIndexLatencies = [];
$tStart = hrtime(true);
while (true) {
    $st = proc_get_status($wProc);
    if (! $st['running']) {
        break;
    }
    $t0 = hrtime(true);
    $engine->search('products', 'iphone', 'contains', $fields, 5000);
    $duringIndexLatencies[] = (hrtime(true) - $t0) / 1e6;
    usleep(2000);
}
$indexElapsedMs = (hrtime(true) - $tStart) / 1e6;
fclose($wPipes[1]);
fclose($wPipes[2]);
proc_close($wProc);

// 3. Search latencies DURING delete + compact
$delIds = [];
for ($i = 1; $i <= 5000; $i++) {
    $delIds[] = (string) ($i * 2);
}
$engine->deleteBatch('products', $delIds);

$compactCode = sprintf(
    'require %s; $e = new %s(new %s(%s, 120000)); $e->compact("products");',
    var_export(__DIR__.'/../../vendor/autoload.php', true),
    SocketEngine::class,
    SocketConnection::class,
    var_export($socketPath, true),
);
$cProc = proc_open([PHP_BINARY, '-r', $compactCode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cPipes);
fclose($cPipes[0]);

$duringCompactLatencies = [];
$tCompactStart = hrtime(true);
while (true) {
    $st = proc_get_status($cProc);
    if (! $st['running']) {
        break;
    }
    $t0 = hrtime(true);
    $engine->search('products', 'iphone', 'contains', $fields, 5000);
    $duringCompactLatencies[] = (hrtime(true) - $t0) / 1e6;
    usleep(2000);
}
$compactElapsedMs = (hrtime(true) - $tCompactStart) / 1e6;
fclose($cPipes[1]);
fclose($cPipes[2]);
proc_close($cProc);

try {
    (new SocketConnection($socketPath, 2000))->send(['op' => 'shutdown', 'payload' => []]);
} catch (Throwable) {
}
proc_terminate($proc);
proc_close($proc);

$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($tempDir);

$report = [
    'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    'base_docs' => $baseDocs,
    'write_docs' => $writeDocs,
    'idle_samples' => count($idleLatencies),
    'idle_p50_ms' => $percentile($idleLatencies, 0.50),
    'idle_p95_ms' => $percentile($idleLatencies, 0.95),
    'idle_p99_ms' => $percentile($idleLatencies, 0.99),
    'during_index_elapsed_ms' => round($indexElapsedMs, 2),
    'during_index_samples' => count($duringIndexLatencies),
    'during_index_p50_ms' => $percentile($duringIndexLatencies, 0.50),
    'during_index_p95_ms' => $percentile($duringIndexLatencies, 0.95),
    'during_index_p99_ms' => $percentile($duringIndexLatencies, 0.99),
    'during_compact_elapsed_ms' => round($compactElapsedMs, 2),
    'during_compact_samples' => count($duringCompactLatencies),
    'during_compact_p50_ms' => $percentile($duringCompactLatencies, 0.50),
    'during_compact_p95_ms' => $percentile($duringCompactLatencies, 0.95),
    'during_compact_p99_ms' => $percentile($duringCompactLatencies, 0.99),
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents($outputPath, $json);
echo $json;
