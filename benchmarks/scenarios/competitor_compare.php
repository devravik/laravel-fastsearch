<?php

declare(strict_types=1);

require __DIR__.'/../../vendor/autoload.php';

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;

$binary = getenv('FASTSEARCH_BINARY') ?: '/tmp/fastsearchd';
if (! is_file($binary) || ! is_executable($binary)) {
    fwrite(STDERR, "Missing fastsearchd binary at {$binary}\n");
    exit(1);
}

$docCount = (int) (getenv('BENCH_DOCS') ?: 100000);
$iterations = (int) (getenv('BENCH_ITERS') ?: 100);
$term = 'iphone';

$brands = ['Acme', 'Nordic', 'Helios', 'Vanguard', 'Vertex', 'Apex', 'Solstice', 'Nimbus', 'Meridian', 'Quasar'];
$categories = ['Widget', 'Gadget', 'Sensor', 'Router', 'Keyboard', 'Monitor', 'Speaker', 'Charger', 'Adapter', 'Scanner'];

$docs = [];
for ($i = 1; $i <= $docCount; $i++) {
    $brand = $brands[$i % count($brands)];
    $cat = $categories[intdiv($i, 3) % count($categories)];
    if ($i === 1337 || $i === 4242 || $i === 8888) {
        $name = "Apple iPhone 16 Pro Edition {$i}";
        $desc = 'Titanium flagship smartphone with OLED display';
        $sku = "APL-IP16-{$i}";
    } else {
        $name = "{$brand} {$cat} Series {$i}";
        $desc = "Reliable hardware unit number {$i} for everyday workloads";
        $sku = sprintf('SKU-%06d', $i);
    }
    $docs[] = [
        'id' => (string) $i,
        'fields' => ['name' => $name, 'description' => $desc, 'sku' => $sku],
    ];
}

$percentile = static function (array $values, float $p): float {
    sort($values);
    $idx = (int) floor((count($values) - 1) * $p);

    return round($values[$idx], 3);
};

$results = [
    'timestamp_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    'dataset_docs' => $docCount,
    'iterations' => $iterations,
    'query' => $term,
    'php_version' => PHP_VERSION,
    'engines' => [],
];

// 1. SQLite LIKE + SQLite FTS5 (trigram)
$sqlite = new PDO('sqlite::memory:');
$sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sqliteVersion = (string) $sqlite->query('SELECT sqlite_version()')->fetchColumn();
$sqlite->exec('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, description TEXT, sku TEXT)');
$sqlite->exec('CREATE VIRTUAL TABLE products_fts USING fts5(name, description, sku, content="products", content_rowid="id", tokenize="trigram")');

$t0 = hrtime(true);
$ins = $sqlite->prepare('INSERT INTO products (id, name, description, sku) VALUES (?, ?, ?, ?)');
$sqlite->beginTransaction();
foreach ($docs as $d) {
    $ins->execute([(int) $d['id'], $d['fields']['name'], $d['fields']['description'], $d['fields']['sku']]);
}
$sqlite->commit();
$sqliteLikeIndexMs = (hrtime(true) - $t0) / 1e6;

$t0 = hrtime(true);
$sqlite->exec('INSERT INTO products_fts(products_fts) VALUES("rebuild")');
$ftsIndexMs = (hrtime(true) - $t0) / 1e6;

$likeStmt = $sqlite->prepare('SELECT CAST(id AS TEXT) FROM products WHERE name LIKE ? OR description LIKE ? OR sku LIKE ? ORDER BY id');
$ftsStmt = $sqlite->prepare('SELECT CAST(rowid AS TEXT) FROM products_fts WHERE products_fts MATCH ? ORDER BY rowid');

$likeArg = "%{$term}%";
$likeStmt->execute([$likeArg, $likeArg, $likeArg]);
$expectedIds = $likeStmt->fetchAll(PDO::FETCH_COLUMN);
sort($expectedIds, SORT_NATURAL);

$ftsStmt->execute([$term]);
$ftsIds = $ftsStmt->fetchAll(PDO::FETCH_COLUMN);
sort($ftsIds, SORT_NATURAL);

$lat = [];
for ($i = 0; $i < $iterations; $i++) {
    $t = hrtime(true);
    $likeStmt->execute([$likeArg, $likeArg, $likeArg]);
    $likeStmt->fetchAll(PDO::FETCH_COLUMN);
    $lat[] = (hrtime(true) - $t) / 1e6;
}
$results['engines']['sqlite_like'] = [
    'version' => $sqliteVersion,
    'index_ms' => round($sqliteLikeIndexMs, 2),
    'parity_ok' => true,
    'p50_ms' => $percentile($lat, 0.50),
    'p95_ms' => $percentile($lat, 0.95),
];

$lat = [];
for ($i = 0; $i < $iterations; $i++) {
    $t = hrtime(true);
    $ftsStmt->execute([$term]);
    $ftsStmt->fetchAll(PDO::FETCH_COLUMN);
    $lat[] = (hrtime(true) - $t) / 1e6;
}
$results['engines']['sqlite_fts5_trigram'] = [
    'version' => $sqliteVersion,
    'index_ms' => round($ftsIndexMs, 2),
    'parity_ok' => ($ftsIds === $expectedIds),
    'p50_ms' => $percentile($lat, 0.50),
    'p95_ms' => $percentile($lat, 0.95),
];

// 2. Optional MySQL / MariaDB InnoDB LIKE (env-var configured, no hardcoded credentials)
$mysqlDb = getenv('FASTSEARCH_MYSQL_DATABASE');
if (is_string($mysqlDb) && $mysqlDb !== '') {
    $host = getenv('FASTSEARCH_MYSQL_HOST') ?: '127.0.0.1';
    $port = getenv('FASTSEARCH_MYSQL_PORT') ?: '3306';
    $user = getenv('FASTSEARCH_MYSQL_USERNAME') ?: 'root';
    $pass = getenv('FASTSEARCH_MYSQL_PASSWORD') ?: '';
    $mysql = new PDO("mysql:host={$host};port={$port};dbname={$mysqlDb};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $mysqlVersion = (string) $mysql->query('SELECT VERSION()')->fetchColumn();
    $mysql->exec('DROP TABLE IF EXISTS bench_products');
    $mysql->exec('CREATE TABLE bench_products (id BIGINT PRIMARY KEY, name VARCHAR(255), description TEXT, sku VARCHAR(64)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $t0 = hrtime(true);
    $mysql->beginTransaction();
    $mIns = $mysql->prepare('INSERT INTO bench_products (id, name, description, sku) VALUES (?, ?, ?, ?)');
    foreach (array_chunk($docs, 500) as $chunk) {
        foreach ($chunk as $d) {
            $mIns->execute([(int) $d['id'], $d['fields']['name'], $d['fields']['description'], $d['fields']['sku']]);
        }
    }
    $mysql->commit();
    $mysqlIndexMs = (hrtime(true) - $t0) / 1e6;

    $mStmt = $mysql->prepare('SELECT CAST(id AS CHAR) FROM bench_products WHERE name LIKE ? OR description LIKE ? OR sku LIKE ? ORDER BY id');
    $mStmt->execute([$likeArg, $likeArg, $likeArg]);
    $mIds = $mStmt->fetchAll(PDO::FETCH_COLUMN);
    sort($mIds, SORT_NATURAL);

    $lat = [];
    for ($i = 0; $i < min($iterations, 50); $i++) {
        $t = hrtime(true);
        $mStmt->execute([$likeArg, $likeArg, $likeArg]);
        $mStmt->fetchAll(PDO::FETCH_COLUMN);
        $lat[] = (hrtime(true) - $t) / 1e6;
    }
    $results['engines']['mysql_or_mariadb_like'] = [
        'version' => $mysqlVersion,
        'index_ms' => round($mysqlIndexMs, 2),
        'parity_ok' => ($mIds === $expectedIds),
        'p50_ms' => $percentile($lat, 0.50),
        'p95_ms' => $percentile($lat, 0.95),
    ];
    $mysql->exec('DROP TABLE IF EXISTS bench_products');
}

// 3. Blood fastsearchd (cold MappedSegment mmap_ro restart)
$tempDir = sys_get_temp_dir().'/fastsearch-comp-'.bin2hex(random_bytes(5));
$socketPath = $tempDir.'/engine.sock';
$indexPath = $tempDir.'/indexes';
mkdir($indexPath, 0700, true);

$startDaemon = static function () use ($binary, $socketPath, $indexPath, $tempDir) {
    $proc = proc_open(
        [$binary, '--socket', $socketPath, '--index-path', $indexPath],
        [0 => ['pipe', 'r'], 1 => ['file', $tempDir.'/out.log', 'a'], 2 => ['file', $tempDir.'/err.log', 'a']],
        $pipes
    );
    if (! is_resource($proc)) {
        throw new RuntimeException('Failed to start fastsearchd');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 3.0;
    while (! file_exists($socketPath) && microtime(true) < $deadline) {
        usleep(10000);
    }

    return $proc;
};

$readRssKb = static function ($proc): ?int {
    $pid = proc_get_status($proc)['pid'];
    $s = @file_get_contents("/proc/{$pid}/status");

    return is_string($s) && preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $s, $m) === 1 ? (int) $m[1] : null;
};

$stopDaemon = static function ($proc) use ($socketPath): void {
    try {
        (new SocketConnection($socketPath, 500))->send(['op' => 'shutdown', 'payload' => []]);
    } catch (Throwable $e) {
    }
    $deadline = microtime(true) + 1.5;
    while (microtime(true) < $deadline) {
        if (! proc_get_status($proc)['running']) {
            break;
        }
        usleep(10000);
    }
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc, 15);
    }
    proc_close($proc);
};

$proc1 = $startDaemon();
$eng = new SocketEngine(new SocketConnection($socketPath, 5000));
$t0 = hrtime(true);
foreach (array_chunk($docs, 1000) as $chunk) {
    $eng->indexBatch('products', $chunk);
}
$eng->commit('products');
$fsIndexMs = (hrtime(true) - $t0) / 1e6;
$stopDaemon($proc1);

$manifest = json_decode((string) file_get_contents($indexPath.'/products.manifest.json'), true);
$segmentBytes = is_array($manifest) && is_int($manifest['segment_bytes'] ?? null) ? $manifest['segment_bytes'] : 0;

// Cold restart serving strictly via MappedSegment (mmap_ro)
$proc2 = $startDaemon();
$idleRssKb = $readRssKb($proc2);
$eng2 = new SocketEngine(new SocketConnection($socketPath, 5000));
$check = $eng2->search('products', $term, 'contains', ['name', 'description', 'sku'], 5000);
$fsIds = $check['ids'];
sort($fsIds, SORT_NATURAL);
$coldRssKb = $readRssKb($proc2);

$lat = [];
$nativeLat = [];
for ($i = 0; $i < $iterations; $i++) {
    $t = hrtime(true);
    $r = $eng2->search('products', $term, 'contains', ['name', 'description', 'sku'], 5000);
    $lat[] = (hrtime(true) - $t) / 1e6;
    $nativeLat[] = ($r['latency_us'] ?? 0) / 1000.0;
}
$stopDaemon($proc2);

$results['engines']['fastsearchd_mmap_ipc'] = [
    'version' => '0.1.0',
    'index_ms' => round($fsIndexMs, 2),
    'docs_per_sec' => round($docCount / max(0.001, $fsIndexMs / 1000.0), 1),
    'segment_bytes' => $segmentBytes,
    'idle_rss_kb' => $idleRssKb,
    'cold_serving_rss_kb' => $coldRssKb,
    'parity_ok' => ($fsIds === $expectedIds),
    'p50_ms' => $percentile($lat, 0.50),
    'p95_ms' => $percentile($lat, 0.95),
    'native_p50_ms' => $percentile($nativeLat, 0.50),
    'native_p95_ms' => $percentile($nativeLat, 0.95),
];

foreach (glob($indexPath.'/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($indexPath);
foreach (glob($tempDir.'/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tempDir);

$json = json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
file_put_contents(__DIR__.'/../results/competitor_100k.json', $json);
echo $json;
