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

$docCount = max(1000, (int) (getenv('PROFILE_DOCS') ?: 260000));
$tmpDir = sys_get_temp_dir().'/fastsearch-m26-prof-'.bin2hex(random_bytes(4));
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

$batch = [];
for ($i = 1; $i <= $docCount; $i++) {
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
if ($batch !== []) {
    $engine->indexBatch('products', $batch, $schema, $sortSchema);
}
$engine->commit('products');
$engine->compact('products');

$sectionNames = [
    1 => 'SCHEMA',
    2 => 'DOCUMENTS',
    3 => 'TERMS',
    4 => 'TRIGRAMS',
    5 => 'TOMBSTONES',
    7 => 'FILTER_BITMAPS',
    8 => 'NUMERIC_INDEX',
    9 => 'SORT_COLUMNS',
    12 => 'STORED_DOCS',
];

$totals = [];
$fileBytes = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($indexPath, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    $sz = $f->getSize();
    if (! str_ends_with($path, '.seg') && ! str_ends_with($path, '.fss')) {
        continue;
    }
    $fp = fopen($path, 'rb');
    if ($fp === false) {
        continue;
    }
    $hdr = fread($fp, 24);
    if ($hdr === false || strlen($hdr) < 24 || substr($hdr, 0, 4) !== 'FSS1') {
        fclose($fp);

        continue;
    }
    $fileBytes += $sz;
    $unp = unpack('vmagic_hi/vver/vflags/Vgen/Vdocs/Vplen', substr($hdr, 4));
    $ver = unpack('v', substr($hdr, 4, 2))[1];
    if ($ver !== 2) {
        fclose($fp);

        continue;
    }
    $secCntRaw = fread($fp, 4);
    $secCnt = unpack('V', $secCntRaw)[1];
    for ($s = 0; $s < $secCnt; $s++) {
        $entry = fread($fp, 32);
        $e = unpack('vsid/vflags/Vres/Poff/Plen/Vcrc/Vcnt', $entry);
        $name = $sectionNames[$e['sid']] ?? "SECTION_{$e['sid']}";
        if (! isset($totals[$name])) {
            $totals[$name] = ['bytes' => 0, 'entries' => 0];
        }
        $totals[$name]['bytes'] += $e['len'];
        $totals[$name]['entries'] += $e['cnt'];
    }
    fclose($fp);
}

$ping = $engine->ping();
arsort($totals);
$report = [
    'doc_count' => $docCount,
    'ping_build' => [
        'release' => $ping['package_release'] ?? $ping['release'] ?? null,
        'git_sha' => $ping['git_sha'] ?? null,
    ],
    'total_segment_bytes' => $fileBytes,
    'total_segment_mib' => round($fileBytes / (1024 * 1024), 2),
    'bytes_per_doc' => $docCount > 0 ? round($fileBytes / $docCount, 1) : 0,
    'sections' => [],
];
foreach ($totals as $name => $info) {
    $report['sections'][$name] = [
        'mib' => round($info['bytes'] / (1024 * 1024), 2),
        'bytes_per_doc' => $docCount > 0 ? round($info['bytes'] / $docCount, 1) : 0,
        'pct' => $fileBytes > 0 ? round(($info['bytes'] / $fileBytes) * 100, 1) : 0,
        'entries' => $info['entries'],
    ];
}

// Verify fuzzy diagnostics payload is populated on real daemon calls
$diagSample = $engine->fuzzy('products', 'Elecronics', ['name'], 1, 10);
$report['fuzzy_diag_sample'] = $diagSample['diagnostics'] ?? null;

echo json_encode($report, JSON_PRETTY_PRINT)."\n";

proc_terminate($proc);
proc_close($proc);
exec('rm -rf '.escapeshellarg($tmpDir));
