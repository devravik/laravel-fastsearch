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

$tmpDir = sys_get_temp_dir().'/fastsearch-m25-diag-'.bin2hex(random_bytes(4));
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
$smaps = static function (int $pid): array {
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

$dirSizeMb = static function (string $dir): float {
    $bytes = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $bytes += $f->getSize();
    }

    return round($bytes / (1024 * 1024), 2);
};

$engine = new SocketEngine(new SocketConnection($socketPath, 30000), [
    'search_ms' => 30000,
    'write_ms' => 60000,
    'maintenance_ms' => 600000,
]);

$schema = [
    'tenant_id' => 'integer',
    'category' => 'string',
    'brand' => 'string',
    'status' => 'string',
    'price' => 'float',
    'stock' => 'integer',
    'rating' => 'float',
    'created_at' => 'integer',
];
$sortSchema = ['price' => 'float', 'created_at' => 'integer', 'rating' => 'float'];
$categories = ['Electronics', 'Accessories', 'Home', 'Office', 'Audio'];
$brands = ['Acme', 'Nova', 'Apex', 'Zenith', 'Pulse'];
$statuses = ['active', 'draft', 'archived'];

$report = ['mem' => [], 'timings_ms' => [], 'checks' => []];
$report['mem']['cold'] = $smaps($pid);

// 1. Index 260,000 realistic products
$t0 = hrtime(true);
$batch = [];
for ($i = 1; $i <= 260_000; $i++) {
    $cat = $categories[$i % 5];
    $brand = $brands[$i % 5];
    $status = $statuses[$i % 3];
    $price = round((($i * 17) % 1000) + 0.99, 2);
    $stock = ($i * 7) % 200;
    $rating = round(1.0 + (($i * 3) % 40) / 10.0, 1);
    $tenant = ($i % 16) + 1;
    $createdAt = 1700000000 + $i;
    $name = "{$brand} {$cat} Pro Widget {$i}";
    $desc = "High performance {$brand} {$cat} item designed for reliable daily use with warranty and fast shipping model {$i}.";
    $batch[] = [
        'id' => $i,
        'fields' => ['name' => $name, 'sku' => "SKU-{$i}", 'brand' => $brand, 'category' => $cat, 'description' => $desc],
        'filters' => [
            'tenant_id' => $tenant,
            'category' => $cat,
            'brand' => $brand,
            'status' => $status,
            'price' => $price,
            'stock' => $stock,
            'rating' => $rating,
            'created_at' => $createdAt,
        ],
        'sorts' => ['price' => $price, 'created_at' => $createdAt, 'rating' => $rating],
        'stored' => ['name' => $name, 'sku' => "SKU-{$i}", 'price' => $price, 'tenant_id' => $tenant, 'category' => $cat],
    ];
    if (count($batch) === 2000) {
        $engine->indexBatch('products', $batch, $schema, $sortSchema);
        $batch = [];
    }
}
$engine->commit('products');
$report['timings_ms']['base_260k_build'] = round((hrtime(true) - $t0) / 1e6, 2);
$report['disk_mb_after_base'] = $dirSizeMb($indexPath);
$report['mem']['after_260k'] = $smaps($pid);

// 2. Measure 10 single-doc deletes (notice re-open cost!)
$delTimes = [];
for ($d = 1; $d <= 10; $d++) {
    $td0 = hrtime(true);
    $engine->deleteBatch('products', [$d]);
    $delTimes[] = (hrtime(true) - $td0) / 1e6;
}
sort($delTimes);
$report['timings_ms']['delete_1_doc_p50'] = round($delTimes[5], 2);
$report['timings_ms']['delete_1_doc_max'] = round(max($delTimes), 2);
$report['mem']['after_10_deletes'] = $smaps($pid);

// 3. Measure 1-doc upsert+commit (after deletes exist!)
$updTimes = [];
for ($u = 1; $u <= 10; $u++) {
    $tu0 = hrtime(true);
    $engine->indexBatch('products', [[
        'id' => 20 + $u,
        'fields' => ['name' => "Nova Electronics Updated {$u}", 'sku' => 'SKU-'.(20 + $u), 'brand' => 'Nova', 'category' => 'Electronics', 'description' => "Updated description {$u}"],
        'filters' => ['tenant_id' => 1, 'category' => 'Electronics', 'brand' => 'Nova', 'status' => 'active', 'price' => 299.99, 'stock' => 50, 'rating' => 4.8, 'created_at' => 1700300000 + $u],
        'sorts' => ['price' => 299.99, 'created_at' => 1700300000 + $u, 'rating' => 4.8],
        'stored' => ['name' => "Nova Electronics Updated {$u}", 'sku' => 'SKU-'.(20 + $u), 'price' => 299.99, 'tenant_id' => 1, 'category' => 'Electronics'],
    ]], $schema, $sortSchema);
    $engine->commit('products');
    $updTimes[] = (hrtime(true) - $tu0) / 1e6;
}
sort($updTimes);
$report['timings_ms']['upsert_1_doc_p50'] = round($updTimes[5], 2);
$report['timings_ms']['upsert_1_doc_max'] = round(max($updTimes), 2);
$report['mem']['after_10_upserts'] = $smaps($pid);

// 4. Measure search timings
$measure = static function (callable $fn, int $iters = 30): array {
    $fn();
    $times = [];
    $errors = 0;
    $last = null;
    for ($i = 0; $i < $iters; $i++) {
        $t0 = hrtime(true);
        try {
            $last = $fn();
        } catch (Throwable $e) {
            $errors++;
        }
        $times[] = (hrtime(true) - $t0) / 1e6;
    }
    sort($times);

    return [
        'p50_ms' => round($times[(int) floor(count($times) * 0.5)], 3),
        'p95_ms' => round($times[min(count($times) - 1, (int) floor(count($times) * 0.95))], 3),
        'errors' => $errors,
        'total' => is_array($last) ? ($last['total_candidates'] ?? null) : null,
    ];
};

$report['search'] = [
    'empty_no_filter' => $measure(fn () => $engine->search('products', '', 'contains', [], 10, [], true, [], 0, true, false)),
    'empty_tenant_1' => $measure(fn () => $engine->search('products', '', 'contains', [], 10, ['field' => 'tenant_id', 'op' => 'eq', 'value' => 1], true, [], 0, true, false)),
    'price_range_100_250' => $measure(fn () => $engine->search('products', '', 'contains', [], 10, ['field' => 'price', 'op' => 'range', 'min' => 100.0, 'max' => 250.0], true, [], 0, true, false)),
    'price_sort_electronics' => $measure(fn () => $engine->search('products', 'Electronics', 'contains', [], 10, [], true, [['field' => 'price', 'direction' => 'asc']], 0, true, false)),
    'substring_idget' => $measure(fn () => $engine->search('products', 'idget', 'contains', [], 10, [], true, [], 0, true, false), 5),
    'single_char_p' => $measure(fn () => $engine->search('products', 'p', 'contains', [], 10, [], true, [], 0, true, false), 5),
    'two_char_pr' => $measure(fn () => $engine->search('products', 'pr', 'contains', [], 10, [], true, [], 0, true, false), 5),
    'fuzzy_d1' => $measure(fn () => $engine->fuzzy('products', 'Elecronics', ['name'], 1, 10), 10),
    'keyword_widget' => $measure(fn () => $engine->search('products', 'Widget', 'contains', [], 10, [], true, [], 0, true, true)),
];
$report['mem']['after_searches'] = $smaps($pid);

// 5. Measure explicit full compact() time & memory!
$tc0 = hrtime(true);
$engine->compact('products');
$report['timings_ms']['explicit_full_compact'] = round((hrtime(true) - $tc0) / 1e6, 2);
$report['disk_mb_after_compact'] = $dirSizeMb($indexPath);
$report['mem']['after_full_compact'] = $smaps($pid);

// 6. Wait a bit and check if RSS stays elevated
usleep(500_000);
$report['mem']['after_idle_500ms'] = $smaps($pid);

echo json_encode($report, JSON_PRETTY_PRINT)."\n";

proc_terminate($proc);
proc_close($proc);
exec('rm -rf '.escapeshellarg($tmpDir));
