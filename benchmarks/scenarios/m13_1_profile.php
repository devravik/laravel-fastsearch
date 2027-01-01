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
$budgetMb = (int) (getenv('BENCH_BUDGET_MB') ?: 128);
$outputPath = getenv('BENCH_OUTPUT') ?: '';

$tempDir = sys_get_temp_dir().'/fastsearch-fs126-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$sampleMem = static function (int $pid): array {
    $status = @file_get_contents("/proc/{$pid}/status") ?: '';
    $smaps = @file_get_contents("/proc/{$pid}/smaps_rollup") ?: '';
    $stat = @file_get_contents("/proc/{$pid}/stat") ?: '';

    $extractKb = static function (string $text, string $key): ?int {
        if (preg_match('/^'.preg_quote($key, '/').':\s+(\d+)\s+kB$/m', $text, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    };

    $minflt = null;
    $majflt = null;
    $parts = preg_split('/\s+/', trim($stat));
    if (is_array($parts) && count($parts) > 12) {
        $minflt = (int) $parts[9];
        $majflt = (int) $parts[11];
    }

    return [
        'vm_rss_kb' => $extractKb($status, 'VmRSS'),
        'vm_hwm_kb' => $extractKb($status, 'VmHWM'),
        'rss_anon_kb' => $extractKb($status, 'RssAnon'),
        'rss_file_kb' => $extractKb($status, 'RssFile'),
        'rss_shmem_kb' => $extractKb($status, 'RssShmem'),
        'pss_kb' => $extractKb($smaps, 'Pss'),
        'private_dirty_kb' => $extractKb($smaps, 'Private_Dirty'),
        'private_clean_kb' => $extractKb($smaps, 'Private_Clean'),
        'shared_clean_kb' => $extractKb($smaps, 'Shared_Clean'),
        'minflt' => $minflt,
        'majflt' => $majflt,
    ];
};

$startDaemon = static function () use ($binary, $socketPath, $indexPath, $budgetMb, $tempDir): array {
    @unlink($socketPath);
    $proc = proc_open(
        [$binary, '--socket', $socketPath, '--index-path', $indexPath, '--memory-budget-mb', (string) $budgetMb],
        [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
        $pipes
    );
    fclose($pipes[0]);
    $deadline = microtime(true) + 5.0;
    while (! file_exists($socketPath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    $st = proc_get_status($proc);

    return ['proc' => $proc, 'pid' => (int) $st['pid']];
};

$d1 = $startDaemon();
$memIdle = $sampleMem($d1['pid']);

$engine = new SocketEngine(new SocketConnection($socketPath, 120000));
$gen = new DatasetGenerator($docCount);
foreach ($gen->batches(1000) as $batch) {
    $engine->indexBatch('products', $batch);
}
$memAfterBatch = $sampleMem($d1['pid']);
$engine->commit('products');
$memAfterCommit = $sampleMem($d1['pid']);

proc_terminate($d1['proc']);
proc_close($d1['proc']);

// Cold restart: before first search vs after cold search vs after warm searches
$d2 = $startDaemon();
$memColdBeforeSearch = $sampleMem($d2['pid']);

$coldEngine = new SocketEngine(new SocketConnection($socketPath, 30000));
$fields = ['name', 'email', 'sku', 'description'];
$t0 = hrtime(true);
$coldEngine->search('products', 'iphone', 'contains', $fields, 5000);
$coldSearchMs = (hrtime(true) - $t0) / 1e6;
$memColdAfterSearch = $sampleMem($d2['pid']);

for ($i = 0; $i < 100; $i++) {
    $coldEngine->search('products', 'iphone', 'contains', $fields, 5000);
}
$memWarm = $sampleMem($d2['pid']);

proc_terminate($d2['proc']);
proc_close($d2['proc']);

$segmentBytes = (int) filesize($indexPath.'/products.gen-1.fss');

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
    'memory_budget_mb' => $budgetMb,
    'segment_bytes' => $segmentBytes,
    'cold_search_ms' => round($coldSearchMs, 3),
    'stages' => [
        'idle' => $memIdle,
        'after_index_batch' => $memAfterBatch,
        'after_commit' => $memAfterCommit,
        'cold_before_search' => $memColdBeforeSearch,
        'cold_after_search' => $memColdAfterSearch,
        'after_warm_searches' => $memWarm,
    ],
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
if ($outputPath !== '') {
    file_put_contents($outputPath, $json);
}
echo $json;
