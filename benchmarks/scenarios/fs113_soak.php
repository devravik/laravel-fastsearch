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

$cycles = (int) (getenv('SOAK_CYCLES') ?: 20);
$docsPerCycle = (int) (getenv('SOAK_DOCS_PER_CYCLE') ?: 1000);
$outputPath = getenv('BENCH_OUTPUT') ?: __DIR__.'/../results/fs113_soak.json';

$tempDir = sys_get_temp_dir().'/fastsearch-fs113-soak-'.bin2hex(random_bytes(4));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$proc = null;

$startDaemon = static function () use (&$proc, $binary, $socketPath, $indexPath, $tempDir): int {
    @unlink($socketPath);
    $proc = proc_open(
        [$binary, '--socket', $socketPath, '--index-path', $indexPath, '--memory-budget-mb', '32'],
        [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
        $pipes
    );
    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to start fastsearchd');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 5.0;
    while (! file_exists($socketPath) && microtime(true) < $deadline) {
        usleep(10000);
    }
    $st = proc_get_status($proc);

    return (int) ($st['pid'] ?? 0);
};

$stopDaemon = static function () use (&$proc, $socketPath): void {
    if (is_resource($proc)) {
        if (file_exists($socketPath)) {
            try {
                (new SocketConnection($socketPath, 2000))->send(['op' => 'shutdown']);
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline) {
                    $st = proc_get_status($proc);
                    if (! $st['running']) {
                        break;
                    }
                    usleep(10000);
                }
            } catch (Throwable) {
            }
        }
        @proc_terminate($proc);
        @proc_close($proc);
        $proc = null;
    }
};

$cleanup = static function () use ($stopDaemon, $tempDir): void {
    $stopDaemon();
    if (is_dir($tempDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($tempDir);
    }
};
register_shutdown_function($cleanup);

$sampleMem = static function (int $pid): array {
    $status = @file_get_contents("/proc/{$pid}/status") ?: '';
    $rssKb = preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $m1) === 1 ? (int) $m1[1] : null;
    $anonKb = preg_match('/^RssAnon:\s+(\d+)\s+kB$/m', $status, $m2) === 1 ? (int) $m2[1] : null;

    return ['vm_rss_kb' => $rssKb, 'rss_anon_kb' => $anonKb];
};

$pid = $startDaemon();
$engine = new SocketEngine(new SocketConnection($socketPath, 30000));
$fields = ['name', 'email', 'sku', 'description'];

$cycleReports = [];
$tStart = hrtime(true);

for ($c = 1; $c <= $cycles; $c++) {
    $gen = new DatasetGenerator($docsPerCycle, seed: 20270101 + $c);
    foreach ($gen->batches(500) as $batch) {
        $shifted = [];
        foreach ($batch as $doc) {
            $id = (string) ((($c - 1) * $docsPerCycle) + (int) $doc['id']);
            $doc['id'] = $id;
            $shifted[] = $doc;
        }
        $engine->indexBatch('soak_products', $shifted);
    }

    // Delete 10% of current cycle's documents to exercise tombstones & compaction
    $delIds = [];
    for ($d = 1; $d <= (int) ($docsPerCycle / 10); $d++) {
        $delIds[] = (string) ((($c - 1) * $docsPerCycle) + $d);
    }
    $engine->deleteBatch('soak_products', $delIds);
    $engine->commit('soak_products');

    if ($c % 5 === 0) {
        $engine->compact('soak_products');
    }

    if ($c % 10 === 0) {
        $stopDaemon();
        $staleTmp = is_dir($indexPath.'/.tmp') ? (glob($indexPath.'/.tmp/*') ?: []) : [];
        if ($staleTmp !== []) {
            throw new RuntimeException('Leftover .tmp entries after graceful shutdown: '.implode(', ', $staleTmp));
        }
        $pid = $startDaemon();
        $engine = new SocketEngine(new SocketConnection($socketPath, 30000));
    }

    $stats = $engine->stats('soak_products');
    $expectedActive = $c * ($docsPerCycle - (int) ($docsPerCycle / 10));
    if ($stats['active_docs'] !== $expectedActive) {
        throw new RuntimeException("Cycle {$c} active_docs mismatch: expected {$expectedActive}, got {$stats['active_docs']}");
    }

    $mem = $sampleMem($pid);
    $cycleReports[] = [
        'cycle' => $c,
        'active_docs' => $stats['active_docs'],
        'vm_rss_kb' => $mem['vm_rss_kb'],
        'rss_anon_kb' => $mem['rss_anon_kb'],
    ];
}

$elapsedSec = round((hrtime(true) - $tStart) / 1e9, 2);

$report = [
    'benchmark' => 'FS-113 Extended Reliability Soak Test',
    'timestamp' => date(DATE_ATOM),
    'cycles' => $cycles,
    'docs_per_cycle' => $docsPerCycle,
    'elapsed_sec' => $elapsedSec,
    'final_active_docs' => $cycleReports[count($cycleReports) - 1]['active_docs'],
    'final_vm_rss_kb' => $cycleReports[count($cycleReports) - 1]['vm_rss_kb'],
    'final_rss_anon_kb' => $cycleReports[count($cycleReports) - 1]['rss_anon_kb'],
    'all_assertions_passed' => true,
    'samples' => $cycleReports,
];

@mkdir(dirname($outputPath), 0755, true);
file_put_contents($outputPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
