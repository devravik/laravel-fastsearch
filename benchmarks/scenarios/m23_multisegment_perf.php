<?php

declare(strict_types=1);

require_once __DIR__.'/../../vendor/autoload.php';

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary) || ! is_executable($binary)) {
    fwrite(STDERR, "fastsearchd binary not found at {$binary}\n");
    exit(1);
}

$tmpDir = sys_get_temp_dir().'/fastsearch-m23-bench-'.bin2hex(random_bytes(4));
$socketPath = $tmpDir.'/engine.sock';
$indexPath = $tmpDir.'/indexes';
mkdir($indexPath, 0700, true);

$cmd = escapeshellarg($binary).' --socket '.escapeshellarg($socketPath).' --index-path '.escapeshellarg($indexPath).' --memory-budget-mb 128';
$proc = proc_open($cmd, [
    0 => ['file', '/dev/null', 'r'],
    1 => ['file', $tmpDir.'/daemon.out', 'w'],
    2 => ['file', $tmpDir.'/daemon.err', 'w'],
], $pipes);

$deadline = microtime(true) + 5.0;
while (microtime(true) < $deadline) {
    if (file_exists($socketPath)) {
        $probe = new SocketEngine(new SocketConnection($socketPath, 500));
        if ($probe->isAvailable()) {
            break;
        }
    }
    usleep(20000);
}

$engine = new SocketEngine(new SocketConnection($socketPath, 5000), [
    'search_ms' => 5000,
    'write_ms' => 60000,
    'maintenance_ms' => 600000,
]);

$schema = ['category' => 'string', 'price' => 'integer'];
$sortSchema = ['price' => 'integer'];
$categories = ['Electronics', 'Accessories', 'Home', 'Office', 'Audio'];
$brands = ['Acme', 'Nova', 'Apex', 'Zenith', 'Pulse'];

// 1. Base 260,000 docs (Segment 0)
$tBase = microtime(true);
$batch = [];
for ($i = 1; $i <= 260_000; $i++) {
    $cat = $categories[$i % 5];
    $brand = $brands[$i % 5];
    $price = ($i * 17) % 1000;
    $title = ($i % 50 === 0) ? "CommonWidget {$brand} Pro {$i}" : "{$brand} Item {$i}";
    $batch[] = [
        'id' => (string) $i,
        'fields' => ['title' => $title, 'sku' => "SKU-{$i}"],
        'filters' => ['category' => $cat, 'price' => $price],
        'sorts' => ['price' => $price],
        'stored' => ['title' => $title, 'category' => $cat, 'price' => $price],
    ];
    if (count($batch) === 2000) {
        $engine->indexBatch('bench260k', $batch, $schema, $sortSchema);
        $batch = [];
    }
}
$engine->commit('bench260k');
$baseElapsed = microtime(true) - $tBase;

// 2. Incremental 10,000 docs (updates + inserts -> Segment 1)
$tInc = microtime(true);
$incBatch = [];
for ($i = 1; $i <= 10_000; $i++) {
    $id = ($i <= 2000) ? $i : (260_000 + $i);
    $cat = $categories[($i + 1) % 5];
    $price = ($i * 31) % 1000;
    $title = "IncrementalWidget Nova {$id}";
    $incBatch[] = [
        'id' => (string) $id,
        'fields' => ['title' => $title, 'sku' => "SKU-{$id}"],
        'filters' => ['category' => $cat, 'price' => $price],
        'sorts' => ['price' => $price],
        'stored' => ['title' => $title, 'category' => $cat, 'price' => $price],
    ];
    if (count($incBatch) === 2000) {
        $engine->indexBatch('bench260k', $incBatch, $schema, $sortSchema);
        $incBatch = [];
    }
}
$engine->commit('bench260k');
$incElapsed = microtime(true) - $tInc;

$stats = $engine->stats('bench260k');

$measure = static function (callable $fn, int $iters = 100): array {
    // Warmup
    for ($w = 0; $w < 5; $w++) {
        $fn();
    }
    $samples = [];
    $errors = 0;
    for ($i = 0; $i < $iters; $i++) {
        $t0 = hrtime(true);
        try {
            $fn();
        } catch (Throwable) {
            $errors++;
        }
        $samples[] = (hrtime(true) - $t0) / 1e6;
    }
    sort($samples);
    $n = count($samples);

    return [
        'p50_ms' => round($samples[(int) floor($n * 0.50)], 3),
        'p95_ms' => round($samples[(int) floor($n * 0.95)], 3),
        'p99_ms' => round($samples[min($n - 1, (int) floor($n * 0.99))], 3),
        'errors' => $errors,
    ];
};

$results = [
    'base_260k_s' => round($baseElapsed, 3),
    'inc_10k_s' => round($incElapsed, 3),
    'segment_count' => $stats['segment_count'] ?? null,
    'active_docs' => $stats['active_docs'] ?? null,
    'exact_id' => $measure(fn () => $engine->search('bench260k', 'SKU-123456', 'exact', ['sku'], 20, [], true, [], 0, true, false)),
    'single_keyword' => $measure(fn () => $engine->search('bench260k', 'Item', 'contains', [], 20, [], true, [], 0, true, true)),
    'common_keyword' => $measure(fn () => $engine->search('bench260k', 'CommonWidget', 'contains', [], 20, [], true, [], 0, true, true)),
    'prefix' => $measure(fn () => $engine->search('bench260k', 'Incremental', 'prefix', [], 20, [], true, [], 0, true, false)),
    'substring' => $measure(fn () => $engine->search('bench260k', 'Widget', 'contains', [], 20, [], true, [], 0, true, true)),
    'sorted_faceted' => $measure(fn () => $engine->search('bench260k', 'CommonWidget', 'contains', ['title'], 20, ['field' => 'category', 'op' => 'eq', 'value' => 'Electronics'], true, [['field' => 'price', 'direction' => 'desc']], 0, true, false, ['category'])),
];

echo json_encode($results, JSON_PRETTY_PRINT)."\n";

proc_terminate($proc);
proc_close($proc);
exec('rm -rf '.escapeshellarg($tmpDir));
