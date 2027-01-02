<?php

declare(strict_types=1);

require_once __DIR__.'/../../vendor/autoload.php';

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
$tmpDir = sys_get_temp_dir().'/fastsearch-m24-prof-'.bin2hex(random_bytes(4));
$socketPath = $tmpDir.'/engine.sock';
$indexPath = $tmpDir.'/indexes';
mkdir($indexPath, 0700, true);

$proc = proc_open([
    $binary,
    '--socket', $socketPath,
    '--index-path', $indexPath,
    '--memory-budget-mb', '128',
], [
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

$status = proc_get_status($proc);
$pid = $status['pid'];

$readSmaps = static function (int $pid): array {
    $raw = @file_get_contents("/proc/{$pid}/smaps_rollup");
    if (! is_string($raw)) {
        return [];
    }
    $out = [];
    foreach (['Rss', 'Pss', 'RssAnon', 'RssFile', 'RssShmem'] as $key) {
        if (preg_match('/^'.$key.':\s+(\d+)\s+kB/m', $raw, $m) === 1) {
            $out[$key.'_mb'] = round(((int) $m[1]) / 1024.0, 2);
        }
    }

    return $out;
};

$engine = new SocketEngine(new SocketConnection($socketPath, 5000), [
    'search_ms' => 5000,
    'write_ms' => 60000,
    'maintenance_ms' => 600000,
]);

$schema = ['tenant_id' => 'integer', 'category' => 'string', 'price' => 'float'];
$sortSchema = ['price' => 'float'];
$categories = ['Electronics', 'Accessories', 'Home', 'Office', 'Audio'];

$memCold = $readSmaps($pid);

// 1. Index 260,000 docs
$batch = [];
for ($i = 1; $i <= 260_000; $i++) {
    $cat = $categories[$i % 5];
    $price = round((($i * 17) % 1000) + 0.99, 2);
    $tenant = ($i % 16) + 1;
    $batch[] = [
        'id' => $i,
        'fields' => ['title' => "Product {$cat} Item {$i}"],
        'filters' => ['tenant_id' => $tenant, 'category' => $cat, 'price' => $price],
        'sorts' => ['price' => $price],
        'stored' => ['title' => "Product {$cat} Item {$i}", 'price' => $price, 'tenant_id' => $tenant],
    ];
    if (count($batch) === 2000) {
        $engine->indexBatch('prof260k', $batch, $schema, $sortSchema);
        $batch = [];
    }
}
$engine->commit('prof260k');
$memAfter260k = $readSmaps($pid);

// 2. 35 single-doc incremental commits (triggers tiered background compaction)
$incLatenciesMs = [];
for ($j = 1; $j <= 35; $j++) {
    $t0 = hrtime(true);
    $engine->indexBatch('prof260k', [[
        'id' => 260_000 + $j,
        'fields' => ['title' => "Product Electronics Update {$j}"],
        'filters' => ['tenant_id' => 1, 'category' => 'Electronics', 'price' => 199.99],
        'sorts' => ['price' => 199.99],
        'stored' => ['title' => "Product Electronics Update {$j}", 'price' => 199.99, 'tenant_id' => 1],
    ]], $schema, $sortSchema);
    $engine->commit('prof260k');
    $incLatenciesMs[] = (hrtime(true) - $t0) / 1e6;
}
usleep(300_000);
$statsAfterInc = $engine->stats('prof260k');
$memAfterIncAndCompact = $readSmaps($pid);

// 3. Verify tenant filter, float range filter, fuzzy search, and price sorting
$tenantRes = $engine->search('prof260k', '', 'contains', [], 20, ['field' => 'tenant_id', 'op' => 'eq', 'value' => 1], true, [], 0, true, false);
$rangeRes = $engine->search('prof260k', '', 'contains', [], 20, ['field' => 'price', 'op' => 'range', 'min' => 100.0, 'max' => 250.0], true, [], 0, true, false);
$fuzzyRes = $engine->fuzzy('prof260k', 'Elecronics', ['title'], 1, 10);

$tSort0 = hrtime(true);
$sortRes = $engine->search('prof260k', 'Electronics', 'contains', [], 10, [], false, [['field' => 'price', 'direction' => 'asc']], 0, true, false);
$sortMs = round((hrtime(true) - $tSort0) / 1e6, 3);

$memAfterQueries = $readSmaps($pid);

sort($incLatenciesMs);
$report = [
    'mem_cold' => $memCold,
    'mem_after_260k' => $memAfter260k,
    'mem_after_35_inc_and_bg_compact' => $memAfterIncAndCompact,
    'mem_after_queries' => $memAfterQueries,
    'inc_35_commits_p50_ms' => round($incLatenciesMs[(int) floor(count($incLatenciesMs) * 0.5)], 3),
    'inc_35_commits_max_ms' => round(max($incLatenciesMs), 3),
    'segment_count_after_bg_compact' => $statsAfterInc['segment_count'] ?? null,
    'active_docs' => $statsAfterInc['active_docs'] ?? null,
    'tenant_1_total' => $tenantRes['total_candidates'],
    'price_range_total' => $rangeRes['total_candidates'],
    'fuzzy_total' => $fuzzyRes['total_candidates'],
    'fuzzy_ids_count' => count($fuzzyRes['ids']),
    'price_sort_ms' => $sortMs,
    'price_sort_total' => $sortRes['total_candidates'],
];

echo json_encode($report, JSON_PRETTY_PRINT)."\n";

proc_terminate($proc);
proc_close($proc);
exec('rm -rf '.escapeshellarg($tmpDir));
