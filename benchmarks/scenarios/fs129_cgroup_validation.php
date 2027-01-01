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
$budgetMb = (int) (getenv('BENCH_BUDGET_MB') ?: 32);
$memoryMax = getenv('BENCH_MEMORY_MAX') ?: '256M';
$memoryHigh = getenv('BENCH_MEMORY_HIGH') ?: '192M';
$outputPath = getenv('BENCH_OUTPUT') ?: __DIR__.'/../results/fs129_cgroup.json';

// Use ext4 disk-backed directory (not tmpfs /tmp) so Linux can reclaim clean RssFile mmap pages under MemoryMax
$baseDir = __DIR__.'/../datasets/fs129-'.bin2hex(random_bytes(4));
$socketPath = '/tmp/fs129-'.bin2hex(random_bytes(4)).'.sock';
$indexPath = $baseDir.'/indexes';
mkdir($indexPath, 0700, true);

$cleanup = static function () use ($socketPath, $baseDir): void {
    if (file_exists($socketPath)) {
        try {
            (new SocketConnection($socketPath, 2000))->send(['op' => 'shutdown']);
        } catch (Throwable) {
        }
        @unlink($socketPath);
    }
    if (is_dir($baseDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($baseDir);
    }
};
register_shutdown_function($cleanup);

$unitName = 'fastsearch-fs129-'.bin2hex(random_bytes(4));
$cmd = [
    'systemd-run',
    '--user',
    '--scope',
    '--unit='.$unitName,
    '-p', 'MemoryMax='.$memoryMax,
    '-p', 'MemoryHigh='.$memoryHigh,
    $binary,
    '--socket', $socketPath,
    '--index-path', $indexPath,
    '--memory-budget-mb', (string) $budgetMb,
];

$proc = proc_open(
    $cmd,
    [0 => ['pipe', 'r'], 1 => ['file', $baseDir.'/out.log', 'a'], 2 => ['file', $baseDir.'/err.log', 'a']],
    $pipes
);
if (! is_resource($proc)) {
    fwrite(STDERR, "Failed to start systemd-run scope\n");
    exit(1);
}
fclose($pipes[0]);

$deadline = microtime(true) + 10.0;
while (! file_exists($socketPath) && microtime(true) < $deadline) {
    usleep(10000);
}
if (! file_exists($socketPath)) {
    fwrite(STDERR, "Daemon socket did not appear at {$socketPath}\n");
    fwrite(STDERR, @file_get_contents($baseDir.'/err.log') ?: '');
    exit(1);
}

$findDaemonPid = static function () use ($socketPath): ?int {
    $out = trim((string) shell_exec('pgrep -f '.escapeshellarg($socketPath).' || true'));
    foreach (explode("\n", $out) as $line) {
        $pid = (int) trim($line);
        if ($pid > 0) {
            $comm = trim((string) @file_get_contents("/proc/{$pid}/comm"));
            if (str_contains($comm, 'fastsearchd')) {
                return $pid;
            }
        }
    }

    return null;
};

$pid = $findDaemonPid();

$sampleMetrics = static function (?int $pid): array {
    if ($pid === null || ! is_dir("/proc/{$pid}")) {
        return [];
    }

    $status = @file_get_contents("/proc/{$pid}/status") ?: '';
    $smaps = @file_get_contents("/proc/{$pid}/smaps_rollup") ?: '';
    $cgroupFile = @file_get_contents("/proc/{$pid}/cgroup") ?: '';

    $extractKb = static function (string $text, string $key): ?int {
        if (preg_match('/^'.preg_quote($key, '/').':\s+(\d+)\s+kB$/m', $text, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    };

    $cgroupPath = null;
    if (preg_match('/^0::(.+)$/m', trim($cgroupFile), $m) === 1) {
        $cgroupPath = '/sys/fs/cgroup'.trim($m[1]);
    }

    $memCurrent = null;
    $memPeak = null;
    if ($cgroupPath !== null && is_dir($cgroupPath)) {
        $cur = @file_get_contents($cgroupPath.'/memory.current');
        $peak = @file_get_contents($cgroupPath.'/memory.peak');
        $memCurrent = $cur !== false ? (int) trim($cur) : null;
        $memPeak = $peak !== false ? (int) trim($peak) : null;
    }

    return [
        'vm_rss_kb' => $extractKb($status, 'VmRSS'),
        'vm_hwm_kb' => $extractKb($status, 'VmHWM'),
        'rss_anon_kb' => $extractKb($status, 'RssAnon'),
        'rss_file_kb' => $extractKb($status, 'RssFile'),
        'pss_kb' => $extractKb($smaps, 'Pss'),
        'cgroup_memory_current_bytes' => $memCurrent,
        'cgroup_memory_peak_bytes' => $memPeak,
    ];
};

$idleMem = $sampleMetrics($pid);

$engine = new SocketEngine(new SocketConnection($socketPath, 120000));
$gen = new DatasetGenerator($docCount);
$t0 = hrtime(true);
$maxCgroupPeak = $idleMem['cgroup_memory_peak_bytes'] ?? 0;

foreach ($gen->batches(1000) as $batch) {
    $engine->indexBatch('products', $batch);
    $snap = $sampleMetrics($pid);
    if (($snap['cgroup_memory_peak_bytes'] ?? 0) > $maxCgroupPeak) {
        $maxCgroupPeak = (int) $snap['cgroup_memory_peak_bytes'];
    }
}
$engine->commit('products');
$indexElapsedSec = (hrtime(true) - $t0) / 1e9;
$afterCommitMem = $sampleMetrics($pid);

$fields = ['name', 'email', 'sku', 'description'];

$expected = $gen->expectedParityIds();

$tCold = hrtime(true);
$coldRes = $engine->search('products', 'iphone', 'contains', $fields, 5000);
$coldMs = (hrtime(true) - $tCold) / 1e6;
$afterColdMem = $sampleMetrics($pid);

$warmLatencies = [];
for ($i = 0; $i < 100; $i++) {
    $ts = hrtime(true);
    $engine->search('products', 'iphone', 'contains', $fields, 5000);
    $warmLatencies[] = (hrtime(true) - $ts) / 1e6;
}
sort($warmLatencies);
$p50 = round($warmLatencies[(int) floor((count($warmLatencies) - 1) * 0.50)], 3);
$p95 = round($warmLatencies[(int) floor((count($warmLatencies) - 1) * 0.95)], 3);
$p99 = round($warmLatencies[(int) floor((count($warmLatencies) - 1) * 0.99)], 3);

$prefixRes = $engine->search('products', 'titan', 'prefix', $fields, 5000);
$exactRes = $engine->search('products', 'apl-ip16-1337', 'exact', $fields, 5000);

$actualContains = $coldRes['ids'];
sort($actualContains, SORT_NATURAL);
$actualPrefix = $prefixRes['ids'];
sort($actualPrefix, SORT_NATURAL);
$actualExact = $exactRes['ids'];
sort($actualExact, SORT_NATURAL);

$parityOk = $actualContains === $expected['iphone']
    && $actualPrefix === $expected['titanium']
    && $actualExact === ($expected['apl-ip16-1337'] ?? ['1337']);

$afterSearchMem = $sampleMetrics($pid);

$report = [
    'benchmark' => 'FS-129 Constrained Memory Cgroup v2 Validation',
    'timestamp' => date(DATE_ATOM),
    'config' => [
        'docs' => $docCount,
        'memory_budget_mb' => $budgetMb,
        'cgroup_memory_max' => $memoryMax,
        'cgroup_memory_high' => $memoryHigh,
        'index_filesystem' => 'ext4',
    ],
    'indexing' => [
        'elapsed_sec' => round($indexElapsedSec, 2),
        'docs_per_sec' => round($docCount / max(0.001, $indexElapsedSec), 1),
    ],
    'search' => [
        'cold_ms' => round($coldMs, 2),
        'warm_p50_ms' => $p50,
        'warm_p95_ms' => $p95,
        'warm_p99_ms' => $p99,
        'parity_ok' => $parityOk,
    ],
    'memory' => [
        'idle' => $idleMem,
        'after_commit' => $afterCommitMem,
        'after_cold_search' => $afterColdMem,
        'after_warm_searches' => $afterSearchMem,
        'observed_max_cgroup_peak_bytes' => $maxCgroupPeak,
    ],
];

@mkdir(dirname($outputPath), 0755, true);
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
