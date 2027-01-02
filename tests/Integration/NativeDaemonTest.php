<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Search\DirectSearchBuilder;
use PHPUnit\Framework\TestCase;

final class NativeDaemonTest extends TestCase
{
    private string $tempDir = '';

    private string $socketPath = '';

    private string $indexPath = '';

    /** @var resource|null */
    private $proc = null;

    protected function setUp(): void
    {
        parent::setUp();

        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run native daemon integration tests.');
        }

        $this->tempDir = sys_get_temp_dir().'/fastsearch-native-'.bin2hex(random_bytes(6));
        $this->socketPath = $this->tempDir.'/engine.sock';
        $this->indexPath = $this->tempDir.'/indexes';
        mkdir($this->indexPath, 0700, true);

        $this->startDaemon($binary);
    }

    protected function tearDown(): void
    {
        $this->stopDaemon();

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->removeDir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_end_to_end_php_to_blood_unix_socket_and_mmap_restart_persistence(): void
    {
        $binary = (string) getenv('FASTSEARCH_BINARY');
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 1000));

        // 1. Ping & protocol version negotiation
        $this->assertTrue($engine->isAvailable());
        $ping = $engine->ping();
        $this->assertSame(1, $ping['protocol_version']);
        $this->assertSame('0.1.0', $ping['engine_version']);

        // 2. Check socket permissions are strictly 0600
        $perms = fileperms($this->socketPath);
        $this->assertIsInt($perms);
        $this->assertSame(0600, $perms & 0777);

        // 3. Batch index + commit (atomic write) + verify (mmap CRC32C)
        $indexed = $engine->indexBatch('products', [
            ['id' => '101', 'fields' => ['name' => 'Apple iPhone 16 Pro', 'description' => 'Titanium smartphone', 'sku' => 'APL-IP16']],
            ['id' => '102', 'fields' => ['name' => 'Samsung Galaxy S25', 'description' => 'Android phone', 'sku' => 'SAM-S25']],
            ['id' => '103', 'fields' => ['name' => 'Triphammer', 'description' => 'Microphone test', 'sku' => 'TRI-01']],
            ['id' => '104', 'fields' => ['name' => 'Café Latte Mug', 'description' => 'Ceramic cup', 'sku' => 'MUG-01']],
        ]);
        $this->assertSame(4, $indexed['indexed']);

        $commit = $engine->commit('products');
        $this->assertSame(1, $commit['generation']);

        $manifestPath = $this->indexPath.'/products.manifest.json';
        $this->assertFileExists($manifestPath);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertSame(1, $manifest['format_version']);
        $this->assertSame(1, $manifest['generation']);
        $this->assertSame(4, $manifest['active_document_count']);
        $this->assertSame('products.gen-1.fss', $manifest['segment_file']);
        $this->assertFileExists($this->indexPath.'/products.gen-1.fss');

        $verified = $engine->verify('products');
        $this->assertTrue($verified['valid']);
        $this->assertSame(4, $verified['doc_count']);

        // 4. Search modes + UTF-8 + trigram false-positive elimination + truncation + query limit
        try {
            $engine->search('products', str_repeat('a', 1100), 'contains', ['name'], 50);
            $this->fail('Expected exception for oversized query.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('PAYLOAD_TOO_LARGE', $e->getMessage());
        }

        $contains = $engine->search('products', 'iphone', 'contains', ['name', 'description', 'sku'], 50);
        $this->assertSame(['101'], $contains['ids']);
        $this->assertFalse($contains['truncated']);

        $short = $engine->search('products', '16', 'contains', ['name'], 50);
        $this->assertSame(['101'], $short['ids']);

        $prefix = $engine->search('products', 'sam gal', 'prefix', ['name'], 50);
        $this->assertSame(['102'], $prefix['ids']);

        $exact = $engine->search('products', 'SAM-S25', 'exact', ['sku'], 50);
        $this->assertSame(['102'], $exact['ids']);

        $tokens = $engine->search('products', 'pro apple', 'tokens', ['name'], 50);
        $this->assertSame(['101'], $tokens['ids']);

        $utf8 = $engine->search('products', 'café', 'contains', ['name'], 50);
        $this->assertSame(['104'], $utf8['ids']);

        // M07 autocomplete & typo-tolerant fuzzy search over Unix socket
        $suggestions = $engine->suggest('products', 'ip', 5);
        $this->assertSame(['ip16', 'iphone'], $suggestions);

        $fuzzy = $engine->fuzzy('products', 'iphoen', ['name'], 1, 10);
        $this->assertSame(['101'], $fuzzy['ids']);
        $this->assertFalse($fuzzy['truncated']);
        $this->assertNotEmpty($fuzzy['scores']);

        // Multi-client burst check: even without manually disconnecting $engine,
        // concurrent forked PHP clients must never block on an idle peer (FS-033).
        if (function_exists('pcntl_fork')) {
            $pids = [];
            for ($c = 0; $c < 4; $c++) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    try {
                        $ce = new SocketEngine(new SocketConnection($this->socketPath, 2000));
                        $res = $ce->search('products', 'iphone', 'contains', ['name'], 10);
                        exit($res['ids'] === ['101'] ? 0 : 1);
                    } catch (\Throwable $e) {
                        exit(2);
                    }
                }
                if ($pid > 0) {
                    $pids[] = $pid;
                }
            }
            foreach ($pids as $pid) {
                pcntl_waitpid($pid, $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }
        }

        try {
            $engine->search('products', 'phone', 'contains', ['name', 'description'], 1);
            $this->fail('Expected CandidateLimitExceededException when matches exceed limit.');
        } catch (CandidateLimitExceededException $e) {
            $this->assertStringContainsString('limit', strtolower($e->getMessage()));
        }

        // 5. Delete + compact (publishes generation 2 and removes obsolete gen-1 segment)
        $del = $engine->deleteBatch('products', ['103']);
        $this->assertSame(1, $del['deleted']);
        $compact = $engine->compact('products');
        $this->assertTrue($compact['compacted']);
        $this->assertSame(3, $compact['active_docs']);
        $this->assertSame(2, $compact['generation']);
        $this->assertFileExists($this->indexPath.'/products.gen-2.fss');
        $this->assertFileDoesNotExist($this->indexPath.'/products.gen-1.fss');

        // 6. Restart daemon and confirm persistence via manifest.json + mmap_ro
        $this->sendShutdown();
        $this->stopDaemon();
        $this->startDaemon($binary);

        $reloaded = new SocketEngine(new SocketConnection($this->socketPath, 1000));
        $stats = $reloaded->stats('products');
        $this->assertSame(3, $stats['active_docs']);
        $this->assertSame(0, $stats['tombstones']);
        $this->assertSame(2, $stats['generation']);

        $afterRestart = $reloaded->search('products', 'iphone', 'contains', ['name'], 50);
        $this->assertSame(['101'], $afterRestart['ids']);

        // 7. Drop index removes manifest and active segment
        $dropped = $reloaded->dropIndex('products');
        $this->assertTrue($dropped['dropped']);
        $this->assertFileDoesNotExist($this->indexPath.'/products.manifest.json');
        $this->assertFileDoesNotExist($this->indexPath.'/products.gen-2.fss');

        $this->sendShutdown();
    }

    public function test_persists_typed_filters_and_evaluates_and_or_ranges_and_nulls(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $filterSchema = [
            'category_id' => 'integer',
            'status' => 'string',
            'price' => 'float',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];

        $engine->indexBatch('filtered_products', [
            [
                'id' => '1',
                'fields' => ['name' => 'Apple iPhone 16 Pro'],
                'filters' => ['category_id' => 10, 'status' => 'active', 'price' => 999.50, 'is_active' => true, 'created_at' => 1700000100],
                'stored' => ['id' => 1, 'name' => 'Apple iPhone 16 Pro', 'price' => 999.50, 'status' => 'active'],
            ],
            [
                'id' => '2',
                'fields' => ['name' => 'Apple iPhone 15'],
                'filters' => ['category_id' => 20, 'status' => 'archived', 'price' => -5.25, 'is_active' => false, 'created_at' => null],
                'stored' => ['id' => 2, 'name' => 'Apple iPhone 15', 'price' => -5.25, 'status' => 'archived'],
            ],
            [
                'id' => '3',
                'fields' => ['name' => 'Apple iPhone 16e'],
                'filters' => ['category_id' => 10, 'status' => 'active', 'price' => 599.00, 'is_active' => true, 'created_at' => 1700000200],
                'stored' => ['id' => 3, 'name' => 'Apple iPhone 16e', 'price' => 599.00, 'status' => 'active'],
            ],
        ], $filterSchema);
        $engine->commit('filtered_products');

        $eq = $engine->search('filtered_products', 'iphone', 'contains', ['name'], 10, [
            'field' => 'category_id',
            'op' => 'eq',
            'value' => 10,
        ]);
        $this->assertSame(['1', '3'], $eq['ids']);

        $range = $engine->search('filtered_products', 'iphone', 'contains', ['name'], 10, [
            'field' => 'price',
            'op' => 'range',
            'min' => 500.0,
            'max' => 700.0,
        ]);
        $this->assertSame(['3'], $range['ids']);

        $andOr = $engine->search('filtered_products', 'iphone', 'contains', ['name'], 10, [
            'op' => 'and',
            'clauses' => [
                ['field' => 'is_active', 'op' => 'eq', 'value' => true],
                [
                    'op' => 'or',
                    'clauses' => [
                        ['field' => 'status', 'op' => 'eq', 'value' => 'archived'],
                        ['field' => 'created_at', 'op' => 'range', 'min' => 1700000150, 'max' => null],
                    ],
                ],
            ],
        ]);
        $this->assertSame(['3'], $andOr['ids']);

        $nulls = $engine->search('filtered_products', '', 'contains', ['name'], 10, [
            'field' => 'created_at',
            'op' => 'is_null',
        ], true);
        $this->assertSame(['2'], $nulls['ids']);
        $this->assertSame([
            ['id' => '2', 'document' => ['id' => 2, 'name' => 'Apple iPhone 15', 'price' => -5.25, 'status' => 'archived']],
        ], $nulls['hits'] ?? []);

        $this->sendShutdown();
    }

    public function test_native_ranking_sorting_and_pagination(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $filterSchema = ['category_id' => 'integer'];
        $sortSchema = ['price' => 'float', 'name' => 'string'];

        $engine->indexBatch('ranked_products', [
            [
                'id' => '1',
                'fields' => ['name' => 'Apple iPhone 16 Pro'],
                'filters' => ['category_id' => 10],
                'sorts' => ['price' => 999.50, 'name' => 'apple iphone 16 pro'],
                'stored' => ['id' => 1, 'name' => 'Apple iPhone 16 Pro', 'price' => 999.50],
            ],
            [
                'id' => '2',
                'fields' => ['name' => 'iPhone'],
                'filters' => ['category_id' => 10],
                'sorts' => ['price' => 499.00, 'name' => 'iphone'],
                'stored' => ['id' => 2, 'name' => 'iPhone', 'price' => 499.00],
            ],
            [
                'id' => '3',
                'fields' => ['name' => 'Case for iPhone 16'],
                'filters' => ['category_id' => 10],
                'sorts' => ['price' => 29.99, 'name' => 'case for iphone 16'],
                'stored' => ['id' => 3, 'name' => 'Case for iPhone 16', 'price' => 29.99],
            ],
        ], $filterSchema, $sortSchema);
        $engine->commit('ranked_products');

        // 1. Relevance ranking: exact 'iPhone' (id 2) ranks first
        $ranked = $engine->search('ranked_products', 'iphone', 'contains', ['name'], 10, [], false, [], 0, false, true);
        $this->assertSame('2', $ranked['ids'][0]);
        $this->assertCount(3, $ranked['scores'] ?? []);
        $this->assertGreaterThan($ranked['scores'][1], $ranked['scores'][0]);

        // 2. Native sorting ascending by price + pagination (offset 1, limit 1)
        $page2 = $engine->search(
            'ranked_products',
            'iphone',
            'contains',
            ['name'],
            1,
            ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
            true,
            [['field' => 'price', 'direction' => 'asc']],
            1,
            true
        );
        $this->assertSame(3, $page2['total_candidates']);
        $this->assertSame(['2'], $page2['ids']);
        $this->assertSame([
            ['id' => '2', 'document' => ['id' => 2, 'name' => 'iPhone', 'price' => 499]],
        ], $page2['hits'] ?? []);

        // 3. Native sorting descending by string name
        $descName = $engine->search(
            'ranked_products',
            'iphone',
            'contains',
            ['name'],
            10,
            [],
            false,
            [['field' => 'name', 'direction' => 'desc']],
            0,
            true
        );
        $this->assertSame(['2', '3', '1'], $descName['ids']);

        $this->sendShutdown();
    }

    public function test_direct_search_builder_with_live_daemon_enforces_tenant_isolation_before_pagination(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $filterSchema = ['tenant_id' => 'integer', 'category_id' => 'integer'];
        $sortSchema = ['price' => 'integer'];

        $engine->indexBatch('direct_products', [
            [
                'id' => '1',
                'fields' => ['name' => 'Apple iPhone 16 Pro'],
                'filters' => ['tenant_id' => 1, 'category_id' => 10],
                'sorts' => ['price' => 1000],
                'stored' => ['id' => 1, 'name' => 'Apple iPhone 16 Pro', 'price' => 1000, 'tenant_id' => 1],
            ],
            [
                'id' => '2',
                'fields' => ['name' => 'Apple iPhone 16 Secret Tenant 2'],
                'filters' => ['tenant_id' => 2, 'category_id' => 10],
                'sorts' => ['price' => 500],
                'stored' => ['id' => 2, 'name' => 'Apple iPhone 16 Secret Tenant 2', 'price' => 500, 'tenant_id' => 2],
            ],
            [
                'id' => '3',
                'fields' => ['name' => 'Apple iPhone 15'],
                'filters' => ['tenant_id' => 1, 'category_id' => 10],
                'sorts' => ['price' => 700],
                'stored' => ['id' => 3, 'name' => 'Apple iPhone 15', 'price' => 700, 'tenant_id' => 1],
            ],
        ], $filterSchema, $sortSchema);
        $engine->commit('direct_products');

        $builder = new DirectSearchBuilder($engine, 'direct_products', [
            'direct_search' => ['require_tenant' => true, 'tenant_column' => 'tenant_id'],
        ]);

        $page1 = $builder
            ->forTenant(1)
            ->search('iphone')
            ->where('category_id', 10)
            ->orderBy('price', 'asc')
            ->paginate(1, 1);

        // Tenant 2's record is excluded before pagination and total count!
        $this->assertSame(2, $page1->total());
        $this->assertSame(2, $page1->lastPage());
        $this->assertSame(['3'], $page1->ids());
        $this->assertSame('Apple iPhone 15', $page1->hits()[0]->get('name'));
        $this->assertSame(700, $page1->hits()[0]->get('price'));

        $this->sendShutdown();
    }

    public function test_faceted_search_respects_tenant_isolation(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $indexName = 'faceted_products';
        $filterSchema = [
            'category_id' => 'integer',
            'tenant_id' => 'integer',
        ];
        $engine->indexBatch($indexName, [
            [
                'id' => '1',
                'fields' => ['name' => 'Apple iPhone 15'],
                'filters' => ['category_id' => 10, 'tenant_id' => 1],
                'stored' => ['id' => 1, 'name' => 'Apple iPhone 15', 'category_id' => 10, 'tenant_id' => 1],
            ],
            [
                'id' => '2',
                'fields' => ['name' => 'Apple iPhone 14'],
                'filters' => ['category_id' => 10, 'tenant_id' => 1],
                'stored' => ['id' => 2, 'name' => 'Apple iPhone 14', 'category_id' => 10, 'tenant_id' => 1],
            ],
            [
                'id' => '3',
                'fields' => ['name' => 'Apple iPhone 13'],
                'filters' => ['category_id' => 20, 'tenant_id' => 1],
                'stored' => ['id' => 3, 'name' => 'Apple iPhone 13', 'category_id' => 20, 'tenant_id' => 1],
            ],
            // Tenant 2 should never appear in Tenant 1's facet counts
            [
                'id' => '4',
                'fields' => ['name' => 'Apple iPhone 16'],
                'filters' => ['category_id' => 99, 'tenant_id' => 2],
                'stored' => ['id' => 4, 'name' => 'Apple iPhone 16', 'category_id' => 99, 'tenant_id' => 2],
            ],
            [
                'id' => '5',
                'fields' => ['name' => 'Apple iPhone 12'],
                'filters' => ['category_id' => 10, 'tenant_id' => 2],
                'stored' => ['id' => 5, 'name' => 'Apple iPhone 12', 'category_id' => 10, 'tenant_id' => 2],
            ],
        ], $filterSchema);
        $engine->commit($indexName);

        $result = (new DirectSearchBuilder($engine, $indexName))
            ->forTenant(1)
            ->search('iphone')
            ->facets(['category_id', 'tenant_id'])
            ->paginate(10);

        $this->assertSame(3, $result->total());
        $facets = $result->facets();
        $this->assertArrayHasKey('category_id', $facets);
        $this->assertArrayHasKey('tenant_id', $facets);
        $this->assertSame(['10' => 2, '20' => 1], $facets['category_id']);
        $this->assertArrayNotHasKey('99', $facets['category_id']);
        $this->assertSame(['1' => 3], $facets['tenant_id']);
        $this->assertArrayNotHasKey('2', $facets['tenant_id']);

        $this->sendShutdown();
    }

    public function test_fuzzy_search_handles_edit_distances_multi_field_and_limits(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('fuzzy_products', [
            ['id' => '1', 'fields' => ['name' => 'Apple iPhone', 'description' => 'Flagship smartphone']],
            ['id' => '2', 'fields' => ['name' => 'Apple iPhona', 'description' => 'Variant model']],
            ['id' => '3', 'fields' => ['name' => 'Samsung Galaxy', 'description' => 'Android flagship with keyboard']],
            ['id' => '4', 'fields' => ['name' => 'Google Pixel', 'description' => 'Camera phone']],
        ]);
        $engine->commit('fuzzy_products');

        // Distance 0: exact match only
        $exact = $engine->fuzzy('fuzzy_products', 'iphone', ['name'], 0, 10);
        $this->assertSame(['1'], $exact['ids']);

        // Distance 1: transposition ('iphoen'), deletion ('iphon'), insertion ('iphhone'), substitution ('iphona')
        foreach (['iphoen', 'iphon', 'iphhone'] as $typo) {
            $res = $engine->fuzzy('fuzzy_products', $typo, ['name'], 1, 10);
            $this->assertContains('1', $res['ids'], "Expected id 1 for typo '{$typo}'");
        }

        // Distance 2 ('iphxxe') rejected at maxDistance=1, matched at maxDistance=2
        $dist1Miss = $engine->fuzzy('fuzzy_products', 'iphxxe', ['name'], 1, 10);
        $this->assertSame([], $dist1Miss['ids']);
        $dist2Hit = $engine->fuzzy('fuzzy_products', 'iphxxe', ['name'], 2, 10);
        $this->assertContains('1', $dist2Hit['ids']);

        // Multi-field fuzzy search matches description ('keybord' -> 'keyboard')
        $multiField = $engine->fuzzy('fuzzy_products', 'keybord', ['name', 'description'], 1, 10);
        $this->assertSame(['3'], $multiField['ids']);

        // Ranking order: exact match ('1') before distance-1 match ('2'); doc '4' only has 'phone' in description
        $rankedNameOnly = $engine->fuzzy('fuzzy_products', 'iphone', ['name'], 1, 10);
        $this->assertSame(['1', '2'], $rankedNameOnly['ids']);
        $this->assertGreaterThan($rankedNameOnly['scores'][1], $rankedNameOnly['scores'][0]);

        // Across both name and description, doc '4' ('phone') matches at distance 1
        $ranked = $engine->fuzzy('fuzzy_products', 'iphone', ['name', 'description'], 1, 10);
        $this->assertSame(['1', '2', '4'], $ranked['ids']);
        $this->assertGreaterThan($ranked['scores'][1], $ranked['scores'][0]);

        // Top-K result limit returns top 1 without throwing; exceeding MAX_CANDIDATE_LIMIT throws
        $topOne = $engine->fuzzy('fuzzy_products', 'iphone', ['name', 'description'], 1, 1);
        $this->assertSame(['1'], $topOne['ids']);
        $this->assertGreaterThanOrEqual(3, $topOne['total_candidates']);
        $this->assertFalse($topOne['truncated']);

        try {
            $engine->fuzzy('fuzzy_products', 'iphone', ['name'], 1, 50001);
            $this->fail('Expected CandidateLimitExceededException when limit exceeds MAX_CANDIDATE_LIMIT');
        } catch (CandidateLimitExceededException $e) {
            $this->assertStringContainsString('exceeded', $e->getMessage());
        }

        $this->sendShutdown();
    }

    public function test_counting_strategies_distinguish_exact_bounded_and_page_only_counts(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $docs = [];
        for ($i = 1; $i <= 10; $i++) {
            $docs[] = [
                'id' => (string) $i,
                'fields' => ['name' => "Wireless Router {$i}"],
                'stored' => ['id' => $i, 'name' => "Wireless Router {$i}"],
            ];
        }
        $engine->indexBatch('count_products', $docs);
        $engine->commit('count_products');

        // 1. Exact count (default)
        $exact = (new DirectSearchBuilder($engine, 'count_products'))
            ->search('wireless')
            ->paginate(3, 1);
        $this->assertSame('exact', $exact->countMode());
        $this->assertTrue($exact->totalIsExact());
        $this->assertSame(10, $exact->total());
        $this->assertTrue($exact->hasMore());
        $this->assertCount(3, $exact->hits());

        // 2. Bounded count (limit = 4 < 10)
        $bounded = (new DirectSearchBuilder($engine, 'count_products'))
            ->search('wireless')
            ->countBounded(4)
            ->paginate(3, 1);
        $this->assertSame('bounded', $bounded->countMode());
        $this->assertFalse($bounded->totalIsExact());
        $this->assertSame(4, $bounded->total());
        $this->assertTrue($bounded->hasMore());
        $this->assertCount(3, $bounded->hits());

        // 3. Page-only / count-free (simplePaginate)
        $simple = (new DirectSearchBuilder($engine, 'count_products'))
            ->search('wireless')
            ->simplePaginate(3, 1);
        $this->assertSame('none', $simple->countMode());
        $this->assertFalse($simple->totalIsExact());
        $this->assertTrue($simple->hasMore());
        $this->assertCount(3, $simple->hits());

        $this->sendShutdown();
    }

    public function test_fuzzy_differential_audit_covers_unicode_and_pigeonhole_boundaries(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $corpus = [
            '1' => 'ab cat café résumé naïve',
            '2' => 'abcde bookkeeper microarchitecture',
            '3' => 'alpha6 beta6789',
            '4' => 'Apple iPhone Pro',
        ];
        $batch = [];
        foreach ($corpus as $id => $text) {
            $batch[] = ['id' => (string) $id, 'fields' => ['name' => $text]];
        }
        $engine->indexBatch('fuzzy_audit', $batch);
        $engine->commit('fuzzy_audit');

        $probes = [
            ['query' => 'café', 'dist' => 0, 'expected' => ['1']],
            ['query' => 'cafe', 'dist' => 2, 'expected' => ['1']],
            ['query' => 'resumé', 'dist' => 2, 'expected' => ['1']],
            ['query' => 'naive', 'dist' => 2, 'expected' => ['1']],
            ['query' => 'ct', 'dist' => 1, 'expected' => ['1']],
            ['query' => 'acbde', 'dist' => 2, 'expected' => ['2']],
            ['query' => 'bokkeeper', 'dist' => 1, 'expected' => ['2']],
            ['query' => 'microarchtiecture', 'dist' => 2, 'expected' => ['2']],
            ['query' => 'alhpa6', 'dist' => 2, 'expected' => ['3']],
            ['query' => 'iphoen', 'dist' => 1, 'expected' => ['4']],
        ];

        foreach ($probes as $probe) {
            $res = $engine->fuzzy('fuzzy_audit', $probe['query'], ['name'], $probe['dist'], 20);
            $actual = $res['ids'];
            sort($actual);
            $expected = $probe['expected'];
            sort($expected);
            $this->assertSame(
                $expected,
                $actual,
                sprintf("Fuzzy parity mismatch for '%s' (d=%d)", $probe['query'], $probe['dist'])
            );
        }

        $this->sendShutdown();
    }

    public function test_schema_validation_rejects_unregistered_filter_sort_and_search_fields(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run native daemon integration tests.');
        }

        $this->startDaemon($binary);

        $conn = new SocketConnection($this->socketPath, 5000);
        $engine = new SocketEngine($conn);

        $engine->indexBatch(
            'products',
            [
                [
                    'id' => '1',
                    'fields' => ['name' => 'Smart Phone'],
                    'filters' => ['status' => 'active'],
                    'sorts' => ['price' => 199.0],
                ],
            ],
            ['status' => 'string'],
            ['price' => 'float'],
        );
        $engine->commit('products');

        // 1. Unregistered filter field -> FIELD_NOT_FILTERABLE
        try {
            $engine->search('products', 'Smart', 'contains', [], 10, [
                'field' => 'created_at',
                'op' => 'range',
                'min' => 1700000000,
                'max' => null,
            ]);
            $this->fail('Expected FIELD_NOT_FILTERABLE exception.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('FIELD_NOT_FILTERABLE', $e->getMessage());
            $this->assertStringContainsString('filterableAttributes', $e->getMessage());
            $this->assertStringContainsString('created_at', $e->getMessage());
        }

        // 2. Unregistered sort field -> FIELD_NOT_SORTABLE ('id' remains allowed)
        $okIdSort = $engine->search('products', 'Smart', 'contains', [], 10, [], false, [['field' => 'id', 'direction' => 'asc']]);
        $this->assertSame(['1'], $okIdSort['ids']);

        try {
            $engine->search('products', 'Smart', 'contains', [], 10, [], false, [['field' => 'created_at', 'direction' => 'desc']]);
            $this->fail('Expected FIELD_NOT_SORTABLE exception.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('FIELD_NOT_SORTABLE', $e->getMessage());
            $this->assertStringContainsString('sortableAttributes', $e->getMessage());
            $this->assertStringContainsString('created_at', $e->getMessage());
        }

        // 3. Unregistered searchable field -> FIELD_NOT_SEARCHABLE
        try {
            $engine->search('products', 'Smart', 'contains', ['description'], 10);
            $this->fail('Expected FIELD_NOT_SEARCHABLE exception.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('FIELD_NOT_SEARCHABLE', $e->getMessage());
            $this->assertStringContainsString('searchableAttributes', $e->getMessage());
            $this->assertStringContainsString('description', $e->getMessage());
        }

        $this->sendShutdown();
    }

    public function test_generation_invalidation_lifecycle_across_workers_compaction_and_restart(): void
    {
        $binary = getenv('FASTSEARCH_BINARY');
        if (! is_string($binary) || $binary === '' || ! is_executable($binary)) {
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run native daemon integration tests.');
        }

        $this->startDaemon($binary);
        $conn = new SocketConnection($this->socketPath, 5000);
        $engine = new SocketEngine($conn);

        $filterSchema = ['tenant_id' => 'integer', 'category_id' => 'integer', 'status' => 'string'];
        $engine->indexBatch('products', [
            [
                'id' => '1',
                'fields' => ['name' => 'Seed Baseline Product'],
                'filters' => ['tenant_id' => 1, 'category_id' => 1, 'status' => 'active'],
            ],
        ], $filterSchema);
        $engine->commit('products');

        // 1. Search for nonexistent product -> empty
        $this->assertSame([], $engine->search('products', 'zxqnonexistent99', 'contains', [], 10)['ids']);

        // 2. Insert matching product and commit -> immediately visible across repeated worker requests
        $engine->indexBatch('products', [
            [
                'id' => '9001',
                'fields' => ['name' => 'zxqnonexistent99 Alpha'],
                'filters' => ['tenant_id' => 1, 'category_id' => 10, 'status' => 'active'],
            ],
        ], $filterSchema);
        $engine->commit('products');

        for ($w = 0; $w < 10; $w++) {
            $res = $engine->search('products', 'zxqnonexistent99', 'contains', [], 10, [
                'op' => 'and',
                'clauses' => [
                    ['field' => 'tenant_id', 'op' => 'eq', 'value' => 1],
                    ['field' => 'category_id', 'op' => 'eq', 'value' => 10],
                ],
            ]);
            $this->assertSame(['9001'], $res['ids']);
        }

        // 3. Update searchable fields -> old term disappears, new term matches
        $engine->indexBatch('products', [
            [
                'id' => '9001',
                'fields' => ['name' => 'updatedkeyword88 Beta'],
                'filters' => ['tenant_id' => 1, 'category_id' => 10, 'status' => 'active'],
            ],
        ], $filterSchema);
        $engine->commit('products');

        $this->assertSame([], $engine->search('products', 'zxqnonexistent99', 'contains', [], 10)['ids']);
        $this->assertSame(['9001'], $engine->search('products', 'updatedkeyword88', 'contains', [], 10)['ids']);

        // 4. Update filter & tenant -> tenant 1 isolated, tenant 2 matches (multi-segment AND)
        $engine->indexBatch('products', [
            [
                'id' => '9001',
                'fields' => ['name' => 'updatedkeyword88 Beta'],
                'filters' => ['tenant_id' => 2, 'category_id' => 20, 'status' => 'active'],
            ],
        ], $filterSchema);
        $engine->commit('products');

        $this->assertSame([], $engine->search('products', 'updatedkeyword88', 'contains', [], 10, [
            'field' => 'tenant_id',
            'op' => 'eq',
            'value' => 1,
        ])['ids']);
        $this->assertSame(['9001'], $engine->search('products', 'updatedkeyword88', 'contains', [], 10, [
            'op' => 'and',
            'clauses' => [
                ['field' => 'tenant_id', 'op' => 'eq', 'value' => 2],
                ['field' => 'category_id', 'op' => 'eq', 'value' => 20],
            ],
        ])['ids']);

        // 5. Delete product, compact, restart daemon, and verify durability
        $engine->deleteBatch('products', ['9001']);
        $this->assertSame([], $engine->search('products', 'updatedkeyword88', 'contains', [], 10)['ids']);

        $engine->compact('products');
        $this->assertSame([], $engine->search('products', 'updatedkeyword88', 'contains', [], 10)['ids']);
        $this->assertSame(['1'], $engine->search('products', 'Baseline', 'contains', [], 10)['ids']);

        $this->sendShutdown();
        $this->stopDaemon();
        $this->startDaemon($binary);
        $restartedEngine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $this->assertSame([], $restartedEngine->search('products', 'updatedkeyword88', 'contains', [], 10)['ids']);
        $this->assertSame(['1'], $restartedEngine->search('products', 'Baseline', 'contains', [], 10, [
            'field' => 'tenant_id',
            'op' => 'eq',
            'value' => 1,
        ])['ids']);

        $this->sendShutdown();
    }

    private function startDaemon(string $binary): void
    {
        if (file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tempDir.'/stdout.log', 'a'],
            2 => ['file', $this->tempDir.'/stderr.log', 'a'],
        ];

        $cmd = [$binary, '--socket', $this->socketPath, '--index-path', $this->indexPath];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $this->proc = $proc;

        $deadline = microtime(true) + 3.0;
        while (! file_exists($this->socketPath) && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertFileExists($this->socketPath, 'fastsearchd did not publish Unix socket in time.');
    }

    private function sendShutdown(): void
    {
        try {
            $conn = new SocketConnection($this->socketPath, 500);
            $conn->send(['op' => 'shutdown', 'payload' => []]);
            $conn->disconnect();
        } catch (\Throwable $e) {
            // Daemon may close immediately on shutdown
        }
    }

    private function stopDaemon(): void
    {
        if (is_resource($this->proc)) {
            $deadline = microtime(true) + 1.5;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($this->proc);
                if (! $status['running']) {
                    break;
                }
                usleep(10000);
            }
            $status = proc_get_status($this->proc);
            if ($status['running']) {
                proc_terminate($this->proc, 15);
            }
            proc_close($this->proc);
        }
        $this->proc = null;
    }

    private function removeDir(string $dir): void
    {
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
