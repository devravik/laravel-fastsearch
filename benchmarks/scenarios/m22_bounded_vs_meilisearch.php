<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../generators/DatasetGenerator.php';

use DevRavik\FastSearch\Benchmarks\Generators\DatasetGenerator;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\EngineLifecycle;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Search\DirectSearchBuilder;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary)) {
    fwrite(STDERR, "FASTSEARCH_BINARY not found at {$binary}\n");
    exit(1);
}

$totalDocs = max(10000, (int) (getenv('BENCH_DOCS') ?: 100000));
$iterations = max(20, (int) (getenv('BENCH_ITERS') ?: 100));
$meiliUrl = getenv('MEILISEARCH_URL') ?: 'http://127.0.0.1:7700';
$meiliKey = getenv('MEILISEARCH_KEY') ?: 'fastsearch-meili-key';

$workDir = sys_get_temp_dir().'/fastsearch_bounded_bench_'.getmypid();
@mkdir($workDir.'/sockets', 0755, true);
@mkdir($workDir.'/indexes', 0755, true);
@mkdir($workDir.'/logs', 0755, true);
$socketPath = $workDir.'/sockets/engine.sock';

function pct(array $vals, float $p): float
{
    if ($vals === []) {
        return 0.0;
    }
    sort($vals);
    $idx = (int) floor(($p / 100.0) * (count($vals) - 1));

    return round($vals[$idx], 3);
}

function httpJson(string $method, string $url, string $key, ?array $body = null): ?array
{
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer '.$key, 'Content-Type: application/json'];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (! is_string($raw) || $code < 200 || $code >= 300) {
        return null;
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : null;
}

function rmDirRec(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir.'/'.$item;
        is_dir($p) ? rmDirRec($p) : @unlink($p);
    }
    @rmdir($dir);
}

$lifecycle = new EngineLifecycle($binary, $socketPath, $workDir.'/indexes', $workDir.'/sockets/pid', $workDir.'/logs/engine.log', 5000);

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
        'maintenance_ms' => 120000,
    ]);

    $meiliAvailable = httpJson('GET', $meiliUrl.'/health', $meiliKey) !== null;
    $meiliDocs = [];

    $gen = new DatasetGenerator($totalDocs);
    $filterSchema = ['tenant_id' => 'integer', 'status' => 'string'];
    foreach ($gen->batches(2000) as $batch) {
        $docs = [];
        foreach ($batch as $row) {
            $idInt = (int) $row['id'];
            $isBroad = ($idInt % 20 === 0); // 5% match (~5,000 hits at 100k)
            $name = $isBroad ? "iphone model {$idInt}" : (($idInt % 25 === 0) ? "superiphone {$idInt}" : $row['fields']['name']);
            $doc = [
                'id' => $row['id'],
                'fields' => ['name' => $name, 'description' => $row['fields']['description']],
                'filters' => ['tenant_id' => 1, 'status' => 'active'],
                'stored' => ['name' => $name],
            ];
            $docs[] = $doc;
            if ($meiliAvailable) {
                $meiliDocs[] = ['id' => $idInt, 'name' => $name, 'description' => $row['fields']['description'], 'tenant_id' => 1, 'status' => 'active'];
            }
        }
        $engine->indexBatch('bench_bounded', $docs, $filterSchema);
        if ($meiliAvailable && count($meiliDocs) >= 10000) {
            httpJson('POST', $meiliUrl.'/indexes/bench_bounded/documents', $meiliKey, $meiliDocs);
            $meiliDocs = [];
        }
    }
    $engine->commitAndConfirm('bench_bounded');

    if ($meiliAvailable) {
        if ($meiliDocs !== []) {
            httpJson('POST', $meiliUrl.'/indexes/bench_bounded/documents', $meiliKey, $meiliDocs);
        }
        httpJson('PATCH', $meiliUrl.'/indexes/bench_bounded/settings', $meiliKey, [
            'filterableAttributes' => ['tenant_id', 'status'],
            'pagination' => ['maxTotalHits' => 1000],
        ]);
        // Wait for Meilisearch tasks to settle
        for ($w = 0; $w < 60; $w++) {
            $tasks = httpJson('GET', $meiliUrl.'/tasks?statuses=enqueued,processing', $meiliKey);
            if (empty($tasks['results'] ?? [])) {
                break;
            }
            usleep(250_000);
        }
    }

    $results = ['total_docs' => $totalDocs, 'iterations' => $iterations, 'fastsearch' => [], 'meilisearch' => []];
    $windows = [20, 100, 500, 1000, 5000, 10000];

    // FastSearch exact (unlimited)
    $phpMs = [];
    $nativeUs = [];
    $reported = 0;
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $r = (new DirectSearchBuilder($engine, 'bench_bounded'))->search('iphone')->countExact()->paginate(20, 1);
        $phpMs[] = (hrtime(true) - $t0) / 1e6;
        $nativeUs[] = $r->latencyUs() / 1000.0;
        $reported = $r->total();
    }
    $results['fastsearch']['exact'] = [
        'reported_hits' => $reported,
        'php_p50_ms' => pct($phpMs, 50),
        'php_p95_ms' => pct($phpMs, 95),
        'native_p50_ms' => pct($nativeUs, 50),
    ];

    // FastSearch page-only (simplePaginate)
    $phpMs = [];
    $nativeUs = [];
    for ($i = 0; $i < $iterations; $i++) {
        $t0 = hrtime(true);
        $r = (new DirectSearchBuilder($engine, 'bench_bounded'))->search('iphone')->simplePaginate(20, 1);
        $phpMs[] = (hrtime(true) - $t0) / 1e6;
        $nativeUs[] = $r->latencyUs() / 1000.0;
    }
    $results['fastsearch']['page_only'] = [
        'php_p50_ms' => pct($phpMs, 50),
        'php_p95_ms' => pct($phpMs, 95),
        'native_p50_ms' => pct($nativeUs, 50),
    ];

    // FastSearch bounded across windows
    foreach ($windows as $w) {
        $phpMs = [];
        $nativeUs = [];
        $reported = 0;
        for ($i = 0; $i < $iterations; $i++) {
            $t0 = hrtime(true);
            $r = (new DirectSearchBuilder($engine, 'bench_bounded'))->search('iphone')->maxTotalHits($w)->countBounded($w)->paginate(20, 1);
            $phpMs[] = (hrtime(true) - $t0) / 1e6;
            $nativeUs[] = $r->latencyUs() / 1000.0;
            $reported = $r->total();
        }
        $results['fastsearch']["bounded_{$w}"] = [
            'reported_hits' => $reported,
            'php_p50_ms' => pct($phpMs, 50),
            'php_p95_ms' => pct($phpMs, 95),
            'native_p50_ms' => pct($nativeUs, 50),
        ];
    }

    if ($meiliAvailable) {
        foreach ([1000, 10000] as $mw) {
            httpJson('PATCH', $meiliUrl.'/indexes/bench_bounded/settings', $meiliKey, [
                'pagination' => ['maxTotalHits' => $mw],
            ]);
            for ($w = 0; $w < 40; $w++) {
                $tasks = httpJson('GET', $meiliUrl.'/tasks?statuses=enqueued,processing', $meiliKey);
                if (empty($tasks['results'] ?? [])) {
                    break;
                }
                usleep(100_000);
            }
            $mMs = [];
            $mHits = 0;
            for ($i = 0; $i < $iterations; $i++) {
                $t0 = hrtime(true);
                $mr = httpJson('POST', $meiliUrl.'/indexes/bench_bounded/search', $meiliKey, [
                    'q' => 'iphone',
                    'limit' => 20,
                    'offset' => 0,
                ]);
                $mMs[] = (hrtime(true) - $t0) / 1e6;
                $mHits = (int) ($mr['estimatedTotalHits'] ?? $mr['totalHits'] ?? 0);
            }
            $results['meilisearch']["max_total_hits_{$mw}"] = [
                'reported_hits' => $mHits,
                'p50_ms' => pct($mMs, 50),
                'p95_ms' => pct($mMs, 95),
            ];
        }
        httpJson('DELETE', $meiliUrl.'/indexes/bench_bounded', $meiliKey);
    }

    @mkdir(__DIR__.'/../results', 0755, true);
    file_put_contents(__DIR__.'/../results/m22_bounded_vs_meilisearch.json', json_encode($results, JSON_PRETTY_PRINT)."\n");
    echo json_encode($results, JSON_PRETTY_PRINT)."\n";
} finally {
    $lifecycle->stop();
    rmDirRec($workDir);
}
