<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../generators/DatasetGenerator.php';

use DevRavik\FastSearch\Benchmarks\Generators\DatasetGenerator;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
$baseDocs = (int) (getenv('BENCH_BASE_DOCS') ?: 100000);
$incDocs = (int) (getenv('BENCH_INC_DOCS') ?: 10000);
$meiliUrl = getenv('MEILISEARCH_URL') ?: 'http://127.0.0.1:7700';
$meiliKey = getenv('MEILISEARCH_KEY') ?: 'fastsearch-meili-key';
$typesenseUrl = getenv('TYPESENSE_URL') ?: 'http://127.0.0.1:8108';
$typesenseKey = getenv('TYPESENSE_KEY') ?: 'fastsearch-typesense-key';

$workDir = sys_get_temp_dir().'/fs_inc_prof_'.getmypid();
@mkdir($workDir.'/sockets', 0755, true);
@mkdir($workDir.'/indexes', 0755, true);
@mkdir($workDir.'/logs', 0755, true);
$socketPath = $workDir.'/sockets/engine.sock';

function httpCall(string $method, string $url, array $headers, ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 120,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $t0 = hrtime(true);
    $raw = curl_exec($ch);
    $ms = (hrtime(true) - $t0) / 1e6;
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $code, 'ms' => round($ms, 2), 'body' => is_string($raw) ? $raw : ''];
}

function rmRec(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir.'/'.$item;
        is_dir($p) ? rmRec($p) : @unlink($p);
    }
    @rmdir($dir);
}

$lc = new EngineLifecycle($binary, $socketPath, $workDir.'/indexes', $workDir.'/sockets/pid', $workDir.'/logs/engine.log', 5000);

try {
    $lc->start();
    for ($i = 0; $i < 40; $i++) {
        if ($lc->isRunning()) {
            break;
        }
        usleep(50_000);
    }

    $eng = new SocketEngine(new SocketConnection($socketPath, 5000, 16_777_216, 1000), [
        'search_ms' => 5000,
        'write_ms' => 120000,
        'maintenance_ms' => 300000,
    ]);

    $fs = ['category_id' => 'integer', 'price' => 'integer', 'status' => 'string'];
    $ss = ['price' => 'integer'];

    // Seed base index
    $gen = new DatasetGenerator($baseDocs);
    $tBase = hrtime(true);
    foreach ($gen->batches(2000) as $batch) {
        $docs = [];
        foreach ($batch as $r) {
            $id = (int) $r['id'];
            $docs[] = [
                'id' => $r['id'],
                'fields' => $r['fields'],
                'filters' => ['category_id' => ($id % 20) + 1, 'price' => 1000 + ($id % 90000), 'status' => 'active'],
                'sorts' => ['price' => 1000 + ($id % 90000)],
                'stored' => ['name' => $r['fields']['name']],
            ];
        }
        $eng->indexBatch('inc_test', $docs, $fs, $ss);
    }
    $eng->commitAndConfirm('inc_test');
    $baseSec = (hrtime(true) - $tBase) / 1e9;

    // 1. Single 10K incremental batch + 1 commit
    $incBatchDocs = [];
    for ($i = 1; $i <= $incDocs; $i++) {
        $id = $baseDocs + $i;
        $incBatchDocs[] = [
            'id' => (string) $id,
            'fields' => ['name' => "Incremental Product {$id}", 'description' => "Batch item {$id}"],
            'filters' => ['category_id' => ($id % 20) + 1, 'price' => 5000 + $i, 'status' => 'active'],
            'sorts' => ['price' => 5000 + $i],
            'stored' => ['name' => "Incremental Product {$id}"],
        ];
    }

    $tIndex = hrtime(true);
    foreach (array_chunk($incBatchDocs, 2000) as $chunk) {
        $eng->indexBatch('inc_test', $chunk, $fs, $ss);
    }
    $indexBatchMs = (hrtime(true) - $tIndex) / 1e6;

    $tCommit = hrtime(true);
    $commitRes = $eng->commitAndConfirm('inc_test');
    $commitMs = (hrtime(true) - $tCommit) / 1e6;
    $total10kMs = $indexBatchMs + $commitMs;

    // 2. 10 x 1K batches (triggers auto-compaction at 8 segments)
    $tChunked = hrtime(true);
    for ($c = 0; $c < 10; $c++) {
        $sub = [];
        for ($j = 0; $j < 1000; $j++) {
            $id = $baseDocs + $incDocs + ($c * 1000) + $j + 1;
            $sub[] = [
                'id' => (string) $id,
                'fields' => ['name' => "Chunked Product {$id}", 'description' => "Chunk {$c}"],
                'filters' => ['category_id' => 1, 'price' => 5000 + $j, 'status' => 'active'],
                'sorts' => ['price' => 5000 + $j],
                'stored' => ['name' => "Chunked Product {$id}"],
            ];
        }
        $eng->indexBatch('inc_test', $sub, $fs, $ss);
        $eng->commitAndConfirm('inc_test');
    }
    $chunked10x1kMs = (hrtime(true) - $tChunked) / 1e6;

    $out = [
        'base_docs' => $baseDocs,
        'base_build_sec' => round($baseSec, 2),
        'fastsearch_10k_single_commit' => [
            'index_batch_ms' => round($indexBatchMs, 2),
            'commit_confirm_ms' => round($commitMs, 2),
            'total_ms' => round($total10kMs, 2),
            'docs_per_sec' => round($incDocs / ($total10kMs / 1000.0), 1),
        ],
        'fastsearch_10x1k_commits' => [
            'total_ms' => round($chunked10x1kMs, 2),
            'docs_per_sec' => round(10000 / ($chunked10x1kMs / 1000.0), 1),
        ],
    ];

    // Meilisearch 10K incremental (measuring acceptance vs completion)
    $mHeaders = ['Authorization: Bearer '.$meiliKey, 'Content-Type: application/json'];
    $mHealth = httpCall('GET', $meiliUrl.'/health', $mHeaders);
    if ($mHealth['code'] === 200) {
        httpCall('DELETE', $meiliUrl.'/indexes/inc_test', $mHeaders);
        // Wait briefly
        usleep(200_000);
        $mBase = [];
        foreach ((new DatasetGenerator($baseDocs))->batches(10000) as $b) {
            $arr = [];
            foreach ($b as $r) {
                $arr[] = ['id' => (int) $r['id'], 'name' => $r['fields']['name'], 'description' => $r['fields']['description'], 'category_id' => 1, 'price' => 5000, 'status' => 'active'];
            }
            $resp = httpCall('POST', $meiliUrl.'/indexes/inc_test/documents', $mHeaders, json_encode($arr));
            $taskUid = json_decode($resp['body'], true)['taskUid'] ?? null;
        }
        // Wait for base
        for ($w = 0; $w < 240; $w++) {
            $st = httpCall('GET', $meiliUrl.'/tasks?statuses=enqueued,processing', $mHeaders);
            if (empty(json_decode($st['body'], true)['results'] ?? [])) {
                break;
            }
            usleep(250_000);
        }

        $mInc = [];
        for ($i = 1; $i <= $incDocs; $i++) {
            $id = $baseDocs + $i;
            $mInc[] = ['id' => $id, 'name' => "Incremental Product {$id}", 'description' => "Batch item {$id}", 'category_id' => 1, 'price' => 5000 + $i, 'status' => 'active'];
        }
        $tM = hrtime(true);
        $mAccept = httpCall('POST', $meiliUrl.'/indexes/inc_test/documents', $mHeaders, json_encode($mInc));
        $mAcceptMs = $mAccept['ms'];
        $taskUid = json_decode($mAccept['body'], true)['taskUid'] ?? null;
        while ($taskUid !== null) {
            $tchk = httpCall('GET', $meiliUrl.'/tasks/'.$taskUid, $mHeaders);
            $td = json_decode($tchk['body'], true);
            if (($td['status'] ?? '') === 'succeeded' || ($td['status'] ?? '') === 'failed') {
                break;
            }
            usleep(20_000);
        }
        $mTotalMs = (hrtime(true) - $tM) / 1e6;
        $out['meilisearch_10k'] = [
            'accept_ms' => $mAcceptMs,
            'completion_ms' => round($mTotalMs, 2),
            'docs_per_sec' => round($incDocs / ($mTotalMs / 1000.0), 1),
        ];
        httpCall('DELETE', $meiliUrl.'/indexes/inc_test', $mHeaders);
    }

    // Typesense 10K incremental
    $tHeaders = ['X-TYPESENSE-API-KEY: '.$typesenseKey, 'Content-Type: text/plain'];
    $tHealth = httpCall('GET', $typesenseUrl.'/health', ['X-TYPESENSE-API-KEY: '.$typesenseKey]);
    if ($tHealth['code'] === 200) {
        httpCall('DELETE', $typesenseUrl.'/collections/inc_test', ['X-TYPESENSE-API-KEY: '.$typesenseKey]);
        httpCall('POST', $typesenseUrl.'/collections', ['X-TYPESENSE-API-KEY: '.$typesenseKey, 'Content-Type: application/json'], json_encode([
            'name' => 'inc_test',
            'fields' => [
                ['name' => 'name', 'type' => 'string'],
                ['name' => 'description', 'type' => 'string'],
                ['name' => 'category_id', 'type' => 'int32'],
                ['name' => 'price', 'type' => 'int32'],
                ['name' => 'status', 'type' => 'string'],
            ],
        ]));
        foreach ((new DatasetGenerator($baseDocs))->batches(10000) as $b) {
            $jsonl = '';
            foreach ($b as $r) {
                $jsonl .= json_encode(['id' => $r['id'], 'name' => $r['fields']['name'], 'description' => $r['fields']['description'], 'category_id' => 1, 'price' => 5000, 'status' => 'active'])."\n";
            }
            httpCall('POST', $typesenseUrl.'/collections/inc_test/documents/import?action=upsert', $tHeaders, $jsonl);
        }
        $tJsonl = '';
        for ($i = 1; $i <= $incDocs; $i++) {
            $id = $baseDocs + $i;
            $tJsonl .= json_encode(['id' => (string) $id, 'name' => "Incremental Product {$id}", 'description' => "Batch item {$id}", 'category_id' => 1, 'price' => 5000 + $i, 'status' => 'active'])."\n";
        }
        $tRes = httpCall('POST', $typesenseUrl.'/collections/inc_test/documents/import?action=upsert', $tHeaders, $tJsonl);
        $lines = array_filter(explode("\n", trim($tRes['body'])));
        $okCount = 0;
        foreach ($lines as $ln) {
            if ((json_decode($ln, true)['success'] ?? false) === true) {
                $okCount++;
            }
        }
        $out['typesense_10k'] = [
            'completion_ms' => $tRes['ms'],
            'succeeded_docs' => $okCount,
            'docs_per_sec' => round($okCount / max(0.001, $tRes['ms'] / 1000.0), 1),
        ];
        httpCall('DELETE', $typesenseUrl.'/collections/inc_test', ['X-TYPESENSE-API-KEY: '.$typesenseKey]);
    }

    echo json_encode($out, JSON_PRETTY_PRINT)."\n";
} finally {
    $lc->stop();
    rmRec($workDir);
}
