<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../generators/DatasetGenerator.php';

use DevRavik\FastSearch\Benchmarks\Generators\DatasetGenerator;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary)) {
    fwrite(STDERR, "FASTSEARCH_BINARY not found at {$binary}\n");
    exit(1);
}

$totalDocs = max(1000, (int) (getenv('BENCH_DOCS') ?: 1_000_000));
$updateBatches = max(1, (int) (getenv('BENCH_UPDATE_BATCHES') ?: 10));
$batchSize = max(100, (int) (getenv('BENCH_MUTATION_BATCH') ?: 1000));
$readerCount = max(1, (int) (getenv('BENCH_READERS') ?: 2));

$workDir = sys_get_temp_dir().'/fastsearch_m21_rw_'.getmypid();
@mkdir($workDir.'/sockets', 0755, true);
@mkdir($workDir.'/indexes', 0755, true);
@mkdir($workDir.'/logs', 0755, true);

$socketPath = $workDir.'/sockets/engine.sock';
$indexName = 'm21_mixed';

$lifecycle = new EngineLifecycle(
    $binary,
    $socketPath,
    $workDir.'/indexes',
    $workDir.'/sockets/fastsearchd.pid',
    $workDir.'/logs/engine.log',
    5000,
    128,
    16,
    2048,
);

function percentileMs(array $samples, float $pct): float
{
    if ($samples === []) {
        return 0.0;
    }
    sort($samples);
    $idx = (int) floor(($pct / 100.0) * (count($samples) - 1));

    return round($samples[$idx], 3);
}

function removeDirRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (! is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir.'/'.$item;
        is_dir($p) ? removeDirRecursive($p) : @unlink($p);
    }
    @rmdir($dir);
}

try {
    $lifecycle->start();
    for ($i = 0; $i < 40; $i++) {
        if ($lifecycle->isRunning()) {
            break;
        }
        usleep(50_000);
    }

    $engine = new SocketEngine(new SocketConnection($socketPath, 5000, 16_777_216, 1000), [
        'search_ms' => 5000,
        'write_ms' => 120000,
        'maintenance_ms' => 600000,
        'job_poll_ms' => 50,
    ]);

    $filterSchema = ['category_id' => 'integer', 'price' => 'integer', 'status' => 'string'];
    $sortSchema = ['price' => 'integer'];

    $tBuildStart = hrtime(true);
    $generator = new DatasetGenerator($totalDocs);
    foreach ($generator->batches(2000) as $batch) {
        $docs = [];
        foreach ($batch as $row) {
            $idInt = (int) $row['id'];
            $cat = ($idInt % 20) + 1;
            $price = 1000 + ($idInt % 90000);
            $status = ($idInt % 10 === 0) ? 'draft' : 'active';
            $docs[] = [
                'id' => $row['id'],
                'fields' => $row['fields'],
                'filters' => ['category_id' => $cat, 'price' => $price, 'status' => $status],
                'sorts' => ['price' => $price],
            ];
        }
        $engine->indexBatch($indexName, $docs, $filterSchema, $sortSchema);
    }
    $indexDirSizeBytes = static function (string $dir): int {
        $bytes = 0;
        if (! is_dir($dir)) {
            return 0;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f instanceof SplFileInfo && $f->isFile()) {
                $bytes += $f->getSize();
            }
        }

        return $bytes;
    };

    $commitRes = $engine->commitAndConfirm($indexName);
    $buildSec = (hrtime(true) - $tBuildStart) / 1e9;
    $bytesAfterBuild = $indexDirSizeBytes($workDir.'/indexes');

    // Start concurrent PHP reader workers
    $stopFile = $workDir.'/stop_readers';
    $readerProcs = [];
    $readerOutFiles = [];
    $readerScript = $workDir.'/reader.php';
    file_put_contents($readerScript, <<<'PHP'
<?php
declare(strict_types=1);
require $argv[1];
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$socketPath = $argv[2];
$indexName = $argv[3];
$stopFile = $argv[4];
$outFile = $argv[5];

$engine = new SocketEngine(new SocketConnection($socketPath, 5000, 16_777_216, 1000), [
    'search_ms' => 5000,
    'write_ms' => 30000,
    'maintenance_ms' => 60000,
]);

$latencies = [];
$errors = 0;
$queries = ['alpha', 'delta', 'aurora', 'quantum'];
$qi = 0;
while (! is_file($stopFile)) {
    $q = $queries[$qi % count($queries)];
    $qi++;
    $t0 = hrtime(true);
    try {
        $engine->search(
            $indexName,
            $q,
            'contains',
            [],
            20,
            ['field' => 'status', 'op' => 'eq', 'value' => 'active'],
            false,
            [['field' => 'price', 'direction' => 'asc']],
            0,
            true,
            false,
        );
        $latencies[] = (hrtime(true) - $t0) / 1e6;
    } catch (Throwable) {
        $errors++;
    }
}
file_put_contents($outFile, json_encode(['latencies' => $latencies, 'errors' => $errors]));
PHP);

    $autoloadPath = realpath(__DIR__.'/../../vendor/autoload.php');
    for ($r = 0; $r < $readerCount; $r++) {
        $outFile = $workDir."/reader_{$r}.json";
        $readerOutFiles[] = $outFile;
        $cmd = sprintf(
            '%s %s %s %s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($readerScript),
            escapeshellarg((string) $autoloadPath),
            escapeshellarg($socketPath),
            escapeshellarg($indexName),
            escapeshellarg($stopFile),
            escapeshellarg($outFile),
        );
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            $readerProcs[] = ['proc' => $proc, 'pipes' => $pipes];
        }
    }

    // Sustained mixed updates + deletes + incremental commits
    $tWriteStart = hrtime(true);
    $totalUpserted = 0;
    $totalDeleted = 0;
    $pubLatenciesMs = [];
    $visibilityLagMs = [];
    $bytesWrittenTotal = $bytesAfterBuild;
    $prevBytes = $bytesAfterBuild;
    for ($b = 0; $b < $updateBatches; $b++) {
        $upserts = [];
        $deletes = [];
        $base = $b * $batchSize;
        $marker = "m21vis{$b}";
        for ($j = 0; $j < $batchSize; $j++) {
            $id = (string) ($base + $j + 1);
            if ($j % 5 === 0) {
                $deletes[] = $id;
            } else {
                $desc = ($j === 1) ? "Sustained write batch {$b} {$marker}" : "Sustained write batch {$b}";
                $upserts[] = [
                    'id' => $id,
                    'fields' => ['name' => "Aurora Updated {$id}", 'description' => $desc],
                    'filters' => ['category_id' => 10, 'price' => 15000 + $j, 'status' => 'active'],
                    'sorts' => ['price' => 15000 + $j],
                ];
            }
        }
        if ($upserts !== []) {
            $engine->indexBatch($indexName, $upserts, $filterSchema, $sortSchema);
            $totalUpserted += count($upserts);
        }
        if ($deletes !== []) {
            $engine->deleteBatch($indexName, $deletes);
            $totalDeleted += count($deletes);
        }
        $tPub0 = hrtime(true);
        $engine->commitAndConfirm($indexName);
        $pubLatenciesMs[] = (hrtime(true) - $tPub0) / 1e6;

        // Measure end-to-end visibility lag until the committed marker is searchable
        $tVis0 = $tPub0;
        $visDeadline = $tVis0 + 5_000_000_000;
        while (hrtime(true) < $visDeadline) {
            $visCheck = $engine->search($indexName, $marker, 'contains', [], 5);
            if (($visCheck['total_candidates'] ?? 0) >= 1) {
                $visibilityLagMs[] = (hrtime(true) - $tVis0) / 1e6;
                break;
            }
            usleep(1000);
        }
        $curBytes = $indexDirSizeBytes($workDir.'/indexes');
        if ($curBytes > $prevBytes) {
            $bytesWrittenTotal += ($curBytes - $prevBytes);
        }
        $prevBytes = $curBytes;
    }
    $writePhaseSec = (hrtime(true) - $tWriteStart) / 1e9;

    // Compaction while readers continue
    $tCompactStart = hrtime(true);
    $compactRes = $engine->compactAndConfirm($indexName);
    $compactSec = (hrtime(true) - $tCompactStart) / 1e9;
    $bytesAfterCompact = $indexDirSizeBytes($workDir.'/indexes');

    file_put_contents($stopFile, 'stop');
    foreach ($readerProcs as $rp) {
        foreach ($rp['pipes'] as $pipe) {
            @fclose($pipe);
        }
        proc_close($rp['proc']);
    }

    $allLatencies = [];
    $totalErrors = 0;
    foreach ($readerOutFiles as $rf) {
        if (is_file($rf)) {
            $data = json_decode((string) file_get_contents($rf), true);
            if (is_array($data)) {
                foreach ($data['latencies'] ?? [] as $lat) {
                    $allLatencies[] = (float) $lat;
                }
                $totalErrors += (int) ($data['errors'] ?? 0);
            }
        }
    }

    $postVerify = $engine->search(
        $indexName,
        'aurora',
        'contains',
        [],
        10,
        ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
        false,
        [['field' => 'price', 'direction' => 'asc']],
        0,
        true,
        false,
    );

    $totalWindowSec = $writePhaseSec + $compactSec;
    $summary = [
        'total_docs' => $totalDocs,
        'initial_build_sec' => round($buildSec, 3),
        'initial_docs_per_sec' => round($totalDocs / max(0.001, $buildSec), 1),
        'update_batches' => $updateBatches,
        'total_upserted' => $totalUpserted,
        'total_deleted' => $totalDeleted,
        'write_phase_sec' => round($writePhaseSec, 3),
        'per_batch_pub_p50_ms' => percentileMs($pubLatenciesMs, 50.0),
        'per_batch_pub_max_ms' => percentileMs($pubLatenciesMs, 100.0),
        'visibility_lag_p50_ms' => percentileMs($visibilityLagMs, 50.0),
        'visibility_lag_max_ms' => percentileMs($visibilityLagMs, 100.0),
        'index_bytes_after_build' => $bytesAfterBuild,
        'index_bytes_after_compact' => $bytesAfterCompact,
        'index_bytes_written_delta' => $bytesWrittenTotal,
        'compact_sec' => round($compactSec, 3),
        'compacted_active_docs' => $compactRes['active_docs'] ?? 0,
        'compacted_generation' => $compactRes['generation'] ?? 0,
        'concurrent_readers' => $readerCount,
        'reader_samples' => count($allLatencies),
        'reader_errors' => $totalErrors,
        'reader_qps' => round(count($allLatencies) / max(0.001, $totalWindowSec), 1),
        'reader_p50_ms' => percentileMs($allLatencies, 50.0),
        'reader_p95_ms' => percentileMs($allLatencies, 95.0),
        'reader_p99_ms' => percentileMs($allLatencies, 99.0),
        'post_compact_v2_hits' => $postVerify['total_candidates'] ?? 0,
    ];

    @mkdir(__DIR__.'/../results', 0755, true);
    file_put_contents(__DIR__.'/../results/m21_mixed_rw.json', json_encode($summary, JSON_PRETTY_PRINT)."\n");
    echo json_encode($summary, JSON_PRETTY_PRINT)."\n";
} finally {
    $lifecycle->stop();
    removeDirRecursive($workDir);
}
