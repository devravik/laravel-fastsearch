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

$docCount = (int) (getenv('BENCH_DOCS') ?: 100000);
$queriesPerWorker = (int) (getenv('BENCH_QPW') ?: 250);
$outputPath = getenv('BENCH_OUTPUT') ?: 'benchmarks/results/fs132_readers.json';

$tempDir = sys_get_temp_dir().'/fastsearch-fs132-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$proc = proc_open(
    [$binary, '--socket', $socketPath, '--index-path', $indexPath, '--memory-budget-mb', '128'],
    [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
    $pipes
);
fclose($pipes[0]);

$deadline = microtime(true) + 5.0;
while (! file_exists($socketPath) && microtime(true) < $deadline) {
    usleep(10000);
}

$engine = new SocketEngine(new SocketConnection($socketPath, 60000));
$gen = new DatasetGenerator($docCount);
foreach ($gen->batches(1000) as $batch) {
    $engine->indexBatch('products', $batch);
}
$engine->commit('products');

$percentile = static function (array $values, float $p): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

$results = [];
foreach ([1, 2, 4, 8] as $concurrency) {
    $workerCode = sprintf(
        'require %s; $e = new %s(new %s(%s, 10000)); '
        .'$lats = []; $ok = true; '
        .'for ($i = 0; $i < %d; $i++) { '
        .'$t0 = hrtime(true); '
        .'$r = $e->search("products", "iphone", "contains", ["name", "email", "sku", "description"], 5000); '
        .'$lats[] = (hrtime(true) - $t0) / 1e6; '
        .'if (empty($r["ids"])) { $ok = false; } '
        .'} echo json_encode(["ok" => $ok, "lats" => $lats]);',
        var_export(__DIR__.'/../../vendor/autoload.php', true),
        SocketEngine::class,
        SocketConnection::class,
        var_export($socketPath, true),
        $queriesPerWorker,
    );

    $procs = [];
    $pipesList = [];
    $tStart = hrtime(true);
    for ($w = 0; $w < $concurrency; $w++) {
        $p = proc_open([PHP_BINARY, '-r', $workerCode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $wp);
        fclose($wp[0]);
        $procs[] = $p;
        $pipesList[] = $wp;
    }

    $allLats = [];
    $allOk = true;
    for ($w = 0; $w < $concurrency; $w++) {
        $out = stream_get_contents($pipesList[$w][1]);
        fclose($pipesList[$w][1]);
        fclose($pipesList[$w][2]);
        $code = proc_close($procs[$w]);
        $decoded = json_decode((string) $out, true);
        if ($code !== 0 || ! is_array($decoded) || ! ($decoded['ok'] ?? false)) {
            $allOk = false;
        }
        if (is_array($decoded['lats'] ?? null)) {
            foreach ($decoded['lats'] as $l) {
                $allLats[] = (float) $l;
            }
        }
    }
    $wallMs = (hrtime(true) - $tStart) / 1e6;
    $totalQueries = $concurrency * $queriesPerWorker;

    $results[(string) $concurrency] = [
        'concurrency' => $concurrency,
        'total_queries' => $totalQueries,
        'wall_ms' => round($wallMs, 2),
        'qps' => round($totalQueries / max(0.001, $wallMs / 1000.0), 1),
        'p50_ms' => $percentile($allLats, 0.50),
        'p95_ms' => $percentile($allLats, 0.95),
        'p99_ms' => $percentile($allLats, 0.99),
        'all_ok' => $allOk,
    ];
}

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
    'dataset_docs' => $docCount,
    'queries_per_worker' => $queriesPerWorker,
    'runs' => $results,
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents($outputPath, $json);
echo $json;
