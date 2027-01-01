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

$docCount = (int) (getenv('BENCH_DOCS') ?: 1000000);
$batchSize = (int) (getenv('BENCH_BATCH') ?: 5000);
$budgetMb = (int) (getenv('BENCH_BUDGET_MB') ?: 128);
$fanIn = (int) (getenv('BENCH_FAN_IN') ?: 16);
$iterations = (int) (getenv('BENCH_ITERS') ?: 100);
$outputPath = getenv('BENCH_OUTPUT') ?: '';
$baseTmp = getenv('BENCH_TMP_DIR') ?: sys_get_temp_dir();

$tempDir = rtrim($baseTmp, '/').'/fastsearch-m13-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$startDaemon = static function () use ($binary, $socketPath, $indexPath, $budgetMb, $fanIn, $tempDir): array {
    @unlink($socketPath);
    $proc = proc_open(
        [
            $binary,
            '--socket', $socketPath,
            '--index-path', $indexPath,
            '--memory-budget-mb', (string) $budgetMb,
            '--merge-fan-in', (string) $fanIn,
        ],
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
    if (! file_exists($socketPath)) {
        fwrite(STDERR, "fastsearchd socket did not appear\n");
        exit(1);
    }

    $status = proc_get_status($proc);

    return ['proc' => $proc, 'pid' => (int) $status['pid']];
};

$readProcMem = static function (int $pid): array {
    $status = @file_get_contents("/proc/{$pid}/status");
    $rssKb = null;
    $hwmKb = null;
    if (is_string($status)) {
        if (preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $m) === 1) {
            $rssKb = (int) $m[1];
        }
        if (preg_match('/^VmHWM:\s+(\d+)\s+kB$/m', $status, $m) === 1) {
            $hwmKb = (int) $m[1];
        }
    }

    return ['rss_kb' => $rssKb, 'hwm_kb' => $hwmKb];
};

$dirBytes = static function (string $dir): int {
    if (! is_dir($dir)) {
        return 0;
    }
    $total = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $total += $file->getSize();
        }
    }

    return $total;
};

$percentile = static function (array $values, float $p): float {
    if ($values === []) {
        return 0.0;
    }
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

$timeoutMs = (int) (getenv('BENCH_TIMEOUT_MS') ?: 1800000);
$daemon = $startDaemon();
$engine = new SocketEngine(new SocketConnection($socketPath, $timeoutMs));
$generator = new DatasetGenerator($docCount);

$peakTmpBytes = 0;
$batchCount = 0;

$tIndex0 = hrtime(true);
try {
    foreach ($generator->batches($batchSize) as $batch) {
        $engine->indexBatch('products', $batch);
        $batchCount++;
        if ($batchCount % 20 === 0) {
            $peakTmpBytes = max($peakTmpBytes, $dirBytes($indexPath));
        }
    }
    $tCommit0 = hrtime(true);
    $engine->commit('products');
    $commitMs = (hrtime(true) - $tCommit0) / 1e6;
} catch (Throwable $e) {
    usleep(50000);
    $st = proc_get_status($daemon['proc']);
    fwrite(STDERR, "\n[DIAGNOSTIC] Daemon status: ".json_encode($st)."\n");
    fwrite(STDERR, '[DIAGNOSTIC] err.log: '.(@file_get_contents($tempDir.'/err.log') ?: '(empty)')."\n");
    fwrite(STDERR, '[DIAGNOSTIC] out.log: '.(@file_get_contents($tempDir.'/out.log') ?: '(empty)')."\n");
    throw $e;
}
$totalIndexMs = (hrtime(true) - $tIndex0) / 1e6;
$batchOnlyMs = $totalIndexMs - $commitMs;

$peakTmpBytes = max($peakTmpBytes, $dirBytes($indexPath));
$indexMem = $readProcMem($daemon['pid']);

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

// Parity check
$parity = [];
$parityOk = true;
$fields = ['name', 'email', 'sku', 'description'];
foreach ($generator->expectedParityIds() as $query => $expectedIds) {
    $res = $engine->search('products', $query, 'contains', $fields, 5000);
    $fsIds = $res['ids'];
    sort($fsIds, SORT_NATURAL);
    $ok = ($fsIds === $expectedIds);
    $parity[$query] = $ok;
    if (! $ok) {
        $parityOk = false;
        fwrite(STDERR, "Parity mismatch for '{$query}': expected=".count($expectedIds).' got='.count($fsIds)."\n");
    }
}

// Restart daemon to measure cold mmap_ro search latency & cold RSS
proc_terminate($daemon['proc']);
proc_close($daemon['proc']);

$coldDaemon = $startDaemon();
$coldEngine = new SocketEngine(new SocketConnection($socketPath, 30000));

$tCold0 = hrtime(true);
$coldRes = $coldEngine->search('products', 'iphone', 'contains', $fields, 5000);
$coldSearchMs = (hrtime(true) - $tCold0) / 1e6;
$coldMem = $readProcMem($coldDaemon['pid']);

// Warm search latency (substring, prefix, exact)
$warmLatencies = ['contains_iphone' => [], 'prefix_apl' => [], 'exact_sku' => []];
$needleExpected = $generator->expectedParityIds();
$skuKeys = array_keys($needleExpected);
$skuQuery = end($skuKeys);

for ($i = 0; $i < $iterations; $i++) {
    $t0 = hrtime(true);
    $coldEngine->search('products', 'iphone', 'contains', $fields, 5000);
    $warmLatencies['contains_iphone'][] = (hrtime(true) - $t0) / 1e6;

    $t1 = hrtime(true);
    $coldEngine->search('products', 'apl-ip16', 'prefix', $fields, 5000);
    $warmLatencies['prefix_apl'][] = (hrtime(true) - $t1) / 1e6;

    $t2 = hrtime(true);
    $coldEngine->search('products', (string) $skuQuery, 'exact', $fields, 5000);
    $warmLatencies['exact_sku'][] = (hrtime(true) - $t2) / 1e6;
}
$warmMem = $readProcMem($coldDaemon['pid']);

proc_terminate($coldDaemon['proc']);
proc_close($coldDaemon['proc']);

// Cleanup temp directory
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
    'batch_size' => $batchSize,
    'memory_budget_mb' => $budgetMb,
    'merge_fan_in' => $fanIn,
    'iterations' => $iterations,
    'php_version' => PHP_VERSION,
    'index_batch_ms' => round($batchOnlyMs, 2),
    'commit_ms' => round($commitMs, 2),
    'total_index_ms' => round($totalIndexMs, 2),
    'docs_per_sec' => round($docCount / max(0.001, $totalIndexMs / 1000.0), 1),
    'segment_bytes' => $segmentBytes,
    'peak_disk_bytes' => $peakTmpBytes,
    'index_vm_hwm_kb' => $indexMem['hwm_kb'],
    'index_vm_rss_kb' => $indexMem['rss_kb'],
    'cold_search_ms' => round($coldSearchMs, 3),
    'cold_vm_rss_kb' => $coldMem['rss_kb'],
    'warm_vm_rss_kb' => $warmMem['rss_kb'],
    'parity_ok' => $parityOk,
    'parity' => $parity,
    'warm_contains_p50_ms' => $percentile($warmLatencies['contains_iphone'], 0.50),
    'warm_contains_p95_ms' => $percentile($warmLatencies['contains_iphone'], 0.95),
    'warm_contains_p99_ms' => $percentile($warmLatencies['contains_iphone'], 0.99),
    'warm_prefix_p50_ms' => $percentile($warmLatencies['prefix_apl'], 0.50),
    'warm_prefix_p95_ms' => $percentile($warmLatencies['prefix_apl'], 0.95),
    'warm_prefix_p99_ms' => $percentile($warmLatencies['prefix_apl'], 0.99),
    'warm_exact_p50_ms' => $percentile($warmLatencies['exact_sku'], 0.50),
    'warm_exact_p95_ms' => $percentile($warmLatencies['exact_sku'], 0.95),
    'warm_exact_p99_ms' => $percentile($warmLatencies['exact_sku'], 0.99),
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
if ($outputPath !== '') {
    file_put_contents($outputPath, $json);
}
echo $json;
