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

$tmpDir = sys_get_temp_dir().'/fastsearch-m26-mem-'.bin2hex(random_bytes(4));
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

$pid = proc_get_status($proc)['pid'];
$mem = static function (int $pid): array {
    $raw = @file_get_contents("/proc/{$pid}/smaps_rollup");
    if (! is_string($raw)) {
        return [];
    }
    $out = [];
    foreach (['Rss', 'Pss', 'RssAnon', 'RssFile'] as $key) {
        if (preg_match('/^'.$key.':\s+(\d+)\s+kB/m', $raw, $m) === 1) {
            $out[$key.'_mb'] = round(((int) $m[1]) / 1024.0, 2);
        }
    }

    return $out;
};

$engine = new SocketEngine(new SocketConnection($socketPath, 30000), [
    'search_ms' => 30000,
    'write_ms' => 60000,
    'maintenance_ms' => 600000,
]);

$schema = ['tenant_id' => 'integer', 'category' => 'string', 'price' => 'float', 'created_at' => 'integer'];
$sortSchema = ['price' => 'float', 'created_at' => 'integer'];
$categories = ['Electronics', 'Accessories', 'Home', 'Office', 'Audio'];

$makeDoc = static function (int $id) use ($categories): array {
    $cat = $categories[$id % 5];
    $price = round((($id * 17) % 1000) + 0.99, 2);
    $tenant = ($id % 16) + 1;
    $name = "Acme {$cat} Widget {$id}";

    return [
        'id' => $id,
        'fields' => ['name' => $name, 'sku' => "SKU-{$id}", 'category' => $cat, 'description' => "Reliable {$cat} product number {$id} with warranty."],
        'filters' => ['tenant_id' => $tenant, 'category' => $cat, 'price' => $price, 'created_at' => 1700000000 + $id],
        'sorts' => ['price' => $price, 'created_at' => 1700000000 + $id],
        'stored' => ['name' => $name, 'price' => $price, 'tenant_id' => $tenant, 'category' => $cat],
    ];
};

$report = ['ping' => $engine->ping(), 'phases' => [], 'timings_ms' => []];
$report['phases']['0_cold'] = $mem($pid);

// Seed 50K base
$batch = [];
for ($i = 1; $i <= 50_000; $i++) {
    $batch[] = $makeDoc($i);
    if (count($batch) === 2000) {
        $engine->indexBatch('products', $batch, $schema, $sortSchema);
        $batch = [];
    }
}
$engine->commit('products');
$report['phases']['1_after_50k_base'] = $mem($pid);

for ($cycle = 1; $cycle <= 2; $cycle++) {
    $prefix = "cycle{$cycle}";

    // 1,000 searches without writes
    $t0 = hrtime(true);
    for ($s = 0; $s < 1000; $s++) {
        $engine->search('products', ($s % 2 === 0) ? 'Widget' : 'Electronics', 'contains', [], 10, ['field' => 'tenant_id', 'op' => 'eq', 'value' => ($s % 16) + 1], true, [], 0, true, true);
    }
    $report['timings_ms']["{$prefix}_1000_searches"] = round((hrtime(true) - $t0) / 1e6, 2);
    $report['phases']["{$prefix}_after_1000_searches"] = $mem($pid);

    // 100 individual commits (updates)
    $t0 = hrtime(true);
    $singleTimes = [];
    for ($u = 1; $u <= 100; $u++) {
        $tu = hrtime(true);
        $engine->indexBatch('products', [$makeDoc(($cycle - 1) * 10000 + $u)], $schema, $sortSchema);
        $engine->commit('products');
        $singleTimes[] = (hrtime(true) - $tu) / 1e6;
    }
    sort($singleTimes);
    $report['timings_ms']["{$prefix}_100_single_commits_total"] = round((hrtime(true) - $t0) / 1e6, 2);
    $report['timings_ms']["{$prefix}_100_single_commits_p50"] = round($singleTimes[50], 3);
    $report['timings_ms']["{$prefix}_100_single_commits_max"] = round(max($singleTimes), 3);
    $report['phases']["{$prefix}_after_100_single_commits"] = $mem($pid);

    // 100 batches of 100 docs
    $t0 = hrtime(true);
    $batchTimes = [];
    for ($b = 0; $b < 100; $b++) {
        $docs = [];
        for ($j = 1; $j <= 100; $j++) {
            $docs[] = $makeDoc(50_000 + ($cycle - 1) * 10_000 + $b * 100 + $j);
        }
        $tb = hrtime(true);
        $engine->indexBatch('products', $docs, $schema, $sortSchema);
        $engine->commit('products');
        $batchTimes[] = (hrtime(true) - $tb) / 1e6;
    }
    sort($batchTimes);
    $report['timings_ms']["{$prefix}_100x100_batches_total"] = round((hrtime(true) - $t0) / 1e6, 2);
    $report['timings_ms']["{$prefix}_100x100_batches_p50"] = round($batchTimes[50], 3);
    $report['timings_ms']["{$prefix}_100x100_batches_max"] = round(max($batchTimes), 3);
    $report['phases']["{$prefix}_after_100x100_batches"] = $mem($pid);

    // Explicit compact
    $t0 = hrtime(true);
    $engine->compact('products');
    $report['timings_ms']["{$prefix}_compact"] = round((hrtime(true) - $t0) / 1e6, 2);
    $report['phases']["{$prefix}_after_compact"] = $mem($pid);

    usleep(500_000);
    $report['phases']["{$prefix}_after_idle_500ms"] = $mem($pid);
    $report['stats_'.$prefix] = $engine->stats('products');
}

echo json_encode($report, JSON_PRETTY_PRINT)."\n";

proc_terminate($proc);
proc_close($proc);
exec('rm -rf '.escapeshellarg($tmpDir));
