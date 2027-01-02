<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Integration;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Engines\SocketEngine;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Search\DirectSearchBuilder;
use PHPUnit\Framework\TestCase;

final class MultiSegmentCorrectnessTest extends TestCase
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
            $this->markTestSkipped('Set FASTSEARCH_BINARY to a built fastsearchd binary to run multi-segment integration tests.');
        }

        $this->tempDir = sys_get_temp_dir().'/fastsearch-multiseg-'.bin2hex(random_bytes(6));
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

    public function test_multi_segment_global_ranking_sorting_and_pagination(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 2000));
        $schema = ['category' => 'string', 'price' => 'integer'];
        $sortSchema = ['price' => 'integer'];

        // Segment 0 (older): exact / high relevance matches for "iphone"
        $engine->indexBatch('products', [
            ['id' => 1, 'fields' => ['title' => 'iphone'], 'filters' => ['category' => 'phone', 'price' => 100], 'sorts' => ['price' => 100], 'stored' => ['title' => 'iphone', 'price' => 100]],
            ['id' => 2, 'fields' => ['title' => 'iphone mini'], 'filters' => ['category' => 'phone', 'price' => 50], 'sorts' => ['price' => 50], 'stored' => ['title' => 'iphone mini', 'price' => 50]],
        ], $schema, $sortSchema);
        $engine->commit('products');

        // Segment 1 (newer): lower relevance match (substring), higher price
        $engine->indexBatch('products', [
            ['id' => 3, 'fields' => ['title' => 'myiphonecase protective cover'], 'filters' => ['category' => 'case', 'price' => 200], 'sorts' => ['price' => 200], 'stored' => ['title' => 'case', 'price' => 200]],
            ['id' => 4, 'fields' => ['title' => 'charger cable'], 'filters' => ['category' => 'cable', 'price' => 10], 'sorts' => ['price' => 10], 'stored' => ['title' => 'charger cable', 'price' => 10]],
        ], $schema, $sortSchema);
        $engine->commit('products');

        // Global relevance ranking: ID 1 (exact) must outrank ID 3 (newer segment)
        $ranked = $engine->search('products', 'iphone', 'contains', ['title'], 10, [], true, [], 0, true, true);
        $this->assertSame(3, $ranked['total_candidates']);
        $this->assertSame('1', $ranked['ids'][0]);
        $this->assertSame('3', $ranked['ids'][2]);

        // Global sort DESC across segments: 3 (200), 1 (100), 2 (50)
        $desc = $engine->search('products', 'iphone', 'contains', ['title'], 10, [], false, [['field' => 'price', 'direction' => 'desc']], 0, true, false);
        $this->assertSame(['3', '1', '2'], $desc['ids']);

        // Global sort ASC + pagination (page 2, size 1 => ID 1)
        $page2 = $engine->search('products', 'iphone', 'contains', ['title'], 1, [], true, [['field' => 'price', 'direction' => 'asc']], 1, true, false);
        $this->assertSame(['1'], $page2['ids']);
        $this->assertSame(3, $page2['total_candidates']);
        $this->assertTrue($page2['has_more']);
        $this->assertSame(100, $page2['hits'][0]['document']['price'] ?? null);
    }

    public function test_multi_segment_facets_and_counts_deduplicate_updates_and_deletes(): void
    {
        $binary = (string) getenv('FASTSEARCH_BINARY');
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 2000));
        $schema = ['category' => 'string'];

        // Segment 0
        $engine->indexBatch('items', [
            ['id' => '1', 'fields' => ['name' => 'widget'], 'filters' => ['category' => 'Electronics'], 'stored' => ['category' => 'Electronics']],
            ['id' => '2', 'fields' => ['name' => 'widget'], 'filters' => ['category' => 'Electronics'], 'stored' => ['category' => 'Electronics']],
            ['id' => '3', 'fields' => ['name' => 'widget'], 'filters' => ['category' => 'Books'], 'stored' => ['category' => 'Books']],
        ], $schema);
        $engine->commit('items');

        // Segment 1: update id=1 to Accessories, delete id=3
        $engine->indexBatch('items', [
            ['id' => '1', 'fields' => ['name' => 'widget'], 'filters' => ['category' => 'Accessories'], 'stored' => ['category' => 'Accessories']],
        ], $schema);
        $engine->deleteBatch('items', ['3']);
        $engine->commit('items');

        $res = $engine->search('items', 'widget', 'contains', ['name'], 10, [], true, [], 0, true, false, ['category']);
        $this->assertSame(2, $res['total_candidates']);
        $this->assertEqualsCanonicalizing(['1', '2'], $res['ids']);
        $this->assertSame(['Accessories' => 1, 'Electronics' => 1], $res['facets']['category'] ?? []);

        // Verify stored doc for id=1 reflects Segment 1's update
        $storedById = [];
        foreach ($res['hits'] ?? [] as $hit) {
            $storedById[$hit['id']] = $hit['document'];
        }
        $this->assertSame('Accessories', $storedById['1']['category'] ?? null);

        // Verify persistence after restart
        $this->stopDaemon();
        $this->startDaemon($binary);

        $afterRestart = $engine->search('items', 'widget', 'contains', ['name'], 10, [], false, [], 0, true, false, ['category']);
        $this->assertSame(2, $afterRestart['total_candidates']);
        $this->assertSame(['Accessories' => 1, 'Electronics' => 1], $afterRestart['facets']['category'] ?? []);
    }

    public function test_unsorted_and_diverse_external_ids_and_short_queries_and_count_modes(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 2000));

        // Segment 0: out-of-order IDs including leading zeros, UUID, ULID
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        $ulid = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $engine->indexBatch('mixed_ids', [
            ['id' => '10', 'fields' => ['name' => 'abacus'], 'stored' => ['tag' => 'ten']],
            ['id' => '2', 'fields' => ['name' => 'abalone'], 'stored' => ['tag' => 'two']],
            ['id' => '00123', 'fields' => ['name' => 'abbreviate'], 'stored' => ['tag' => 'old-00123']],
            ['id' => $uuid, 'fields' => ['name' => 'absolute'], 'stored' => ['tag' => 'uuid']],
            ['id' => $ulid, 'fields' => ['name' => 'abstract'], 'stored' => ['tag' => 'ulid']],
        ]);
        $engine->commit('mixed_ids');

        // Segment 1: update 00123, delete 10
        $engine->indexBatch('mixed_ids', [
            ['id' => '00123', 'fields' => ['name' => 'abbreviate updated'], 'stored' => ['tag' => 'new-00123']],
        ]);
        $engine->deleteBatch('mixed_ids', ['10']);
        $engine->commit('mixed_ids');

        // 2-char short query "ab" across segments
        $shortExact = $engine->search('mixed_ids', 'ab', 'contains', ['name'], 10, [], true, [], 0, true, false, [], 'exact', 0);
        $this->assertSame(4, $shortExact['total_candidates']);
        $this->assertTrue($shortExact['total_is_exact']);
        $this->assertNotContains('10', $shortExact['ids']);
        $this->assertContains('00123', $shortExact['ids']);
        $this->assertContains($uuid, $shortExact['ids']);
        $this->assertContains($ulid, $shortExact['ids']);

        $storedMap = [];
        foreach ($shortExact['hits'] ?? [] as $hit) {
            $storedMap[$hit['id']] = $hit['document'];
        }
        $this->assertSame('new-00123', $storedMap['00123']['tag'] ?? null);

        // Bounded count mode (limit=2)
        $bounded = $engine->search('mixed_ids', 'ab', 'contains', ['name'], 2, [], false, [], 0, true, false, [], 'bounded', 2);
        $this->assertSame(2, $bounded['total_candidates']);
        $this->assertFalse($bounded['total_is_exact']);
        $this->assertTrue($bounded['has_more']);
    }

    public function test_adaptive_background_compaction_merges_segments_above_soft_limit(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Commit 9 incremental segments (exceeds COMPACTION_SOFT_SEGMENTS = 8)
        for ($i = 1; $i <= 9; $i++) {
            $engine->indexBatch('bg_compact', [
                ['id' => (string) $i, 'fields' => ['title' => 'adaptive item '.$i]],
            ]);
            $engine->commit('bg_compact');
        }

        // Poll briefly for background compaction to reduce segment count below soft limit
        $deadline = microtime(true) + 5.0;
        $segCount = 9;
        while (microtime(true) < $deadline) {
            $stats = $engine->stats('bg_compact');
            $segCount = (int) ($stats['segment_count'] ?? 9);
            if ($segCount <= 4) {
                break;
            }
            usleep(25000);
        }

        $this->assertLessThanOrEqual(4, $segCount);
        $res = $engine->search('bg_compact', 'adaptive', 'contains', ['title'], 20, [], false, [], 0, true, false);
        $this->assertSame(9, $res['total_candidates']);
    }

    public function test_cross_segment_float_range_tenant_filter_and_global_fuzzy_ranking(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Segment 0: float prices + tenant_id
        $engine->indexBatch('m24_filters', [
            ['id' => 1, 'fields' => ['title' => 'Electronics Laptop'], 'filters' => ['tenant_id' => 1, 'price' => 199.99], 'sorts' => ['price' => 199.99]],
            ['id' => 2, 'fields' => ['title' => 'Elecronics Tablet'], 'filters' => ['tenant_id' => 2, 'price' => 249.50], 'sorts' => ['price' => 249.50]],
        ], ['tenant_id' => 'integer', 'price' => 'float'], ['price' => 'float']);
        $engine->commit('m24_filters');

        // Segment 1: integer price + missing price on id=4 + exact fuzzy match
        $engine->indexBatch('m24_filters', [
            ['id' => 3, 'fields' => ['title' => 'Electronics Phone'], 'filters' => ['tenant_id' => 1, 'price' => 200], 'sorts' => ['price' => 200]],
            ['id' => 4, 'fields' => ['title' => 'Cable'], 'filters' => ['tenant_id' => 1]],
        ], ['tenant_id' => 'integer', 'price' => 'integer'], ['price' => 'integer']);
        $engine->commit('m24_filters');

        // Tenant filter across both segments
        $t1 = $engine->search('m24_filters', '', 'contains', [], 10, ['field' => 'tenant_id', 'op' => 'eq', 'value' => 1], false, [], 0, true, false);
        $this->assertSame(3, $t1['total_candidates']);
        $this->assertEqualsCanonicalizing(['1', '3', '4'], $t1['ids']);

        // Cross-segment float/integer range filter
        $range = $engine->search('m24_filters', '', 'contains', [], 10, ['field' => 'price', 'op' => 'range', 'min' => 150.0, 'max' => 220.0], false, [['field' => 'price', 'direction' => 'asc']], 0, true, false);
        $this->assertSame(['1', '3'], $range['ids']);

        // Multi-segment fuzzy search: top-1 returns full cross-segment total_candidates (3), not capped at per-segment limit (2)
        $fuzzy = $engine->fuzzy('m24_filters', 'Electronics', ['title'], 1, 1);
        $this->assertCount(1, $fuzzy['ids']);
        $this->assertSame(3, $fuzzy['total_candidates']);
        $this->assertFalse($fuzzy['truncated']);
    }

    public function test_ping_build_metadata_stats_telemetry_and_fuzzy_hidden_exclusion(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $ping = $engine->ping();
        $this->assertSame('0.0.28', $ping['blood_version']);
        $this->assertSame(2, $ping['segment_format_version']);
        $this->assertIsString($ping['package_release']);
        $this->assertIsString($ping['git_sha']);

        // Segment 0: id 1 (best fuzzy match) and id 2 (second match)
        $engine->indexBatch('fuzzy_hidden', [
            ['id' => 1, 'fields' => ['title' => 'iphone']],
            ['id' => 2, 'fields' => ['title' => 'iphona']],
        ]);
        $engine->commit('fuzzy_hidden');

        // Segment 1: supersede id 1 so it no longer matches "iphone"
        $engine->indexBatch('fuzzy_hidden', [
            ['id' => 1, 'fields' => ['title' => 'completely unrelated']],
        ]);
        $engine->commit('fuzzy_hidden');

        // Requesting limit=1 must exclude hidden id 1 BEFORE capping and return id 2!
        $fuzzy = $engine->fuzzy('fuzzy_hidden', 'iphone', ['title'], 1, 1);
        $this->assertSame(['2'], $fuzzy['ids']);
        $this->assertFalse($fuzzy['truncated']);

        $stats = $engine->stats('fuzzy_hidden');
        $this->assertArrayHasKey('mapped_segment_bytes', $stats);
        $this->assertArrayHasKey('visibility_hidden_ids', $stats);
        $this->assertSame(1, $stats['visibility_hidden_ids']);
        $this->assertGreaterThan(0, $stats['mapped_segment_bytes']);
        $this->assertArrayHasKey('active_readers', $stats);
        $this->assertArrayHasKey('timings', $stats);
        $this->assertIsArray($stats['timings']);
        foreach ([
            'compact_queue_wait_ms',
            'compact_build_ms',
            'segment_verify_ms',
            'visibility_build_ms',
            'registry_lock_wait_ms',
            'manifest_publish_ms',
            'snapshot_cleanup_ms',
            'heap_trim_ms',
        ] as $key) {
            $this->assertArrayHasKey($key, $stats['timings']);
        }
    }

    public function test_incremental_delete_and_reupsert_visibility_across_multiple_segments(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Segment 0: docs 1, 2, 3
        $engine->indexBatch('inc_vis', [
            ['id' => 1, 'fields' => ['title' => 'alpha widget'], 'filters' => ['tenant_id' => 1, 'category' => 'a'], 'stored' => ['title' => 'alpha v1']],
            ['id' => 2, 'fields' => ['title' => 'alpha gadget'], 'filters' => ['tenant_id' => 1, 'category' => 'a'], 'stored' => ['title' => 'alpha g']],
            ['id' => 3, 'fields' => ['title' => 'alpha tool'], 'filters' => ['tenant_id' => 2, 'category' => 'b'], 'stored' => ['title' => 'alpha t']],
        ], ['tenant_id' => 'integer', 'category' => 'string']);
        $engine->commit('inc_vis');

        // Segment 1: supersede doc 1 with new category
        $engine->indexBatch('inc_vis', [
            ['id' => 1, 'fields' => ['title' => 'alpha widget updated'], 'filters' => ['tenant_id' => 1, 'category' => 'b'], 'stored' => ['title' => 'alpha v2']],
        ], ['tenant_id' => 'integer', 'category' => 'string']);
        $engine->commit('inc_vis');

        // Delete doc 1 (exists in BOTH segment 0 and segment 1) -> incremental delete visibility must hide both
        $engine->deleteBatch('inc_vis', [1]);

        $res = $engine->search('inc_vis', 'alpha', 'contains', [], 10, [], true, [], 0, true, false, ['category']);
        $this->assertEqualsCanonicalizing(['2', '3'], $res['ids']);
        $this->assertSame(2, $res['total_candidates']);
        $this->assertEquals(['a' => 1, 'b' => 1], $res['facets']['category'] ?? []);

        // Tenant 1 must see only doc 2 (not deleted doc 1)
        $t1 = $engine->search('inc_vis', 'alpha', 'contains', [], 10, ['field' => 'tenant_id', 'op' => 'eq', 'value' => 1], true, [], 0, true, false);
        $this->assertSame(['2'], $t1['ids']);

        // Re-upsert doc 1 in segment 2 -> must reappear with v3 data and updated facet
        $engine->indexBatch('inc_vis', [
            ['id' => 1, 'fields' => ['title' => 'alpha widget restored'], 'filters' => ['tenant_id' => 1, 'category' => 'c'], 'stored' => ['title' => 'alpha v3']],
        ], ['tenant_id' => 'integer', 'category' => 'string']);
        $engine->commit('inc_vis');

        $afterRestore = $engine->search('inc_vis', 'alpha', 'contains', [], 10, [], true, [], 0, true, false, ['category']);
        $this->assertEqualsCanonicalizing(['1', '2', '3'], $afterRestore['ids']);
        $this->assertSame(3, $afterRestore['total_candidates']);
        $this->assertEquals(['a' => 1, 'b' => 1, 'c' => 1], $afterRestore['facets']['category'] ?? []);
    }

    public function test_flat_document_normalization_and_direct_fuzzy_mode(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Passing flat Eloquent toSearchableArray()-style documents must index fields, filters, sorts, and stored data
        $engine->indexBatch('flat_direct', [
            [
                'id' => 101,
                'name' => 'Wireless Headphones Pro',
                'sku' => 'WH-101',
                'tenant_id' => 1,
                'price' => 149.99,
                'status' => 'active',
            ],
            [
                'id' => 102,
                'name' => 'Bluetooth Speaker Mini',
                'sku' => 'BS-102',
                'tenant_id' => 2,
                'price' => 49.50,
                'status' => 'active',
            ],
        ]);
        $engine->commit('flat_direct');

        $direct = new DirectSearchBuilder($engine, 'flat_direct');
        $filtered = $direct
            ->search('Wireless', null, 'contains')
            ->forTenant(1)
            ->where('price', '>=', 100.0)
            ->paginate(10, 1);

        $this->assertSame(1, $filtered->total());
        $this->assertSame('101', $filtered->hits()[0]->id());
        $this->assertSame('WH-101', $filtered->hits()[0]->document()['sku'] ?? null);

        // Short identifier tokens without whitespace remain filterable; prose fields with spaces are not auto-bitmap-indexed
        $skuFiltered = (new DirectSearchBuilder($engine, 'flat_direct'))
            ->search('', null, 'contains')
            ->where('sku', '=', 'WH-101')
            ->paginate(10, 1);
        $this->assertSame(1, $skuFiltered->total());
        $this->assertSame('101', $skuFiltered->hits()[0]->id());

        try {
            (new DirectSearchBuilder($engine, 'flat_direct'))
                ->search('', null, 'contains')
                ->where('name', '=', 'Wireless Headphones Pro')
                ->paginate(10, 1);
            $this->fail('Expected FIELD_NOT_FILTERABLE for non-filterable prose field.');
        } catch (FastSearchException $e) {
            $this->assertStringContainsString('FIELD_NOT_FILTERABLE', $e->getMessage());
        }

        // DirectSearchBuilder::search(..., 'fuzzy') must execute native fuzzy search cleanly
        $fuzzyRes = (new DirectSearchBuilder($engine, 'flat_direct'))
            ->search('Wireles', ['name'], 'fuzzy')
            ->fuzzyDistance(1)
            ->paginate(10, 1);
        $this->assertSame(1, $fuzzyRes->total());
        $this->assertSame('101', $fuzzyRes->hits()[0]->id());

        // Fuzzy search must refuse to silently bypass tenant/filter constraints
        $this->expectException(FastSearchException::class);
        (new DirectSearchBuilder($engine, 'flat_direct'))
            ->search('Wireles', ['name'], 'fuzzy')
            ->forTenant(1)
            ->paginate(10, 1);
    }

    public function test_flat_numeric_strings_preserve_filters_and_sorts_across_batch(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Simulate MySQL DECIMAL/numeric-string payloads where doc 1 establishes inferred float/int schema
        $engine->indexBatch('flat_numstr', [
            ['id' => 1, 'name' => 'Alpha Widget', 'price' => '19.99', 'stock' => 10],
            ['id' => 2, 'name' => 'Beta Widget', 'price' => '9.50', 'stock' => '2'],
            ['id' => 3, 'name' => 'Gamma Widget', 'price' => '29.99', 'stock' => '5'],
        ]);
        $engine->commit('flat_numstr');

        $sorted = $engine->search('flat_numstr', 'Widget', 'contains', [], 10, [], false, [['field' => 'price', 'direction' => 'asc']], 0, true, false);
        $this->assertSame(['2', '1', '3'], $sorted['ids']);

        $stockSorted = $engine->search('flat_numstr', 'Widget', 'contains', [], 10, [], false, [['field' => 'stock', 'direction' => 'asc']], 0, true, false);
        $this->assertSame(['2', '3', '1'], $stockSorted['ids']);

        $ranged = $engine->search('flat_numstr', 'Widget', 'contains', [], 10, ['field' => 'price', 'op' => 'range', 'min' => 15.0, 'max' => 35.0], false, [['field' => 'price', 'direction' => 'desc']], 0, true, false);
        $this->assertSame(['3', '1'], $ranged['ids']);
    }

    public function test_drop_index_removes_all_segments_and_invalidates_reader_cache_on_recreate(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('drop_recreate', [
            ['id' => 1, 'fields' => ['title' => 'legacy alpha record'], 'filters' => ['tenant_id' => 1]],
        ], ['tenant_id' => 'integer']);
        $engine->commit('drop_recreate');

        $engine->indexBatch('drop_recreate', [
            ['id' => 2, 'fields' => ['title' => 'legacy beta record'], 'filters' => ['tenant_id' => 1]],
        ], ['tenant_id' => 'integer']);
        $engine->commit('drop_recreate');

        // Warm reader worker CachedMap across both segments
        $before = $engine->search('drop_recreate', 'legacy', 'contains', [], 10);
        $this->assertEqualsCanonicalizing(['1', '2'], $before['ids']);

        $engine->dropIndex('drop_recreate');
        $leftover = glob($this->indexPath.'/drop_recreate.gen-*.fss') ?: [];
        $this->assertSame([], $leftover);

        // Recreate immediately with same name (starts again at gen-1.fss with new inode)
        $engine->indexBatch('drop_recreate', [
            ['id' => 99, 'fields' => ['title' => 'fresh recreated record'], 'filters' => ['tenant_id' => 2]],
        ], ['tenant_id' => 'integer']);
        $engine->commit('drop_recreate');

        // Must never serve stale cached inode data from dropped index
        for ($i = 0; $i < 16; $i++) {
            $oldHit = $engine->search('drop_recreate', 'legacy', 'contains', [], 10);
            $this->assertSame([], $oldHit['ids']);

            $newHit = $engine->search('drop_recreate', 'fresh', 'contains', [], 10);
            $this->assertSame(['99'], $newHit['ids']);
        }
    }

    public function test_multisegment_invalid_filter_on_older_segment_fails_closed(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Segment 0 has float-typed price filter
        $engine->indexBatch('seg_filter_fail', [
            ['id' => 1, 'fields' => ['title' => 'sensor'], 'filters' => ['price' => 12.50]],
        ], ['price' => 'float']);
        $engine->commit('seg_filter_fail');

        // Segment 1 has no price filter schema, so validating only against newest segment would allow string value
        $engine->indexBatch('seg_filter_fail', [
            ['id' => 2, 'fields' => ['title' => 'sensor'], 'filters' => ['category' => 'hw']],
        ], ['category' => 'string']);
        $engine->commit('seg_filter_fail');

        // Invalid scalar string for float field must never bypass the filter on older segment
        $unmatched = $engine->search('seg_filter_fail', 'sensor', 'contains', [], 10, ['field' => 'price', 'op' => 'eq', 'value' => 'not-a-float']);
        $this->assertSame([], $unmatched['ids']);

        // Invalid range bound must fail closed with FastSearchException
        $this->expectException(FastSearchException::class);
        $engine->search('seg_filter_fail', 'sensor', 'contains', [], 10, ['field' => 'price', 'op' => 'range', 'min' => 'not-a-float']);
    }

    public function test_fuzzy_pigeonhole_ranks_exact_match_above_typo(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        $engine->indexBatch('fuzzy_rank', [
            ['id' => 1, 'fields' => ['title' => 'microarchtiecture overview']],
            ['id' => 2, 'fields' => ['title' => 'microarchitecture overview']],
        ]);
        $engine->commit('fuzzy_rank');

        // Query len >= 9 with distance 2 hits the pigeonhole trigram path
        $res = $engine->fuzzy('fuzzy_rank', 'microarchitecture', ['title'], 2, 10);
        $this->assertSame(['2', '1'], $res['ids']);
        $this->assertGreaterThan($res['scores'][1], $res['scores'][0]);
    }

    public function test_fuzzy_field_restriction_matches_only_requested_field_before_and_after_compaction(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));

        // Segment 0: mixes name-only, description-only, plural boundary, and pigeonhole cases
        $seg0 = [
            ['id' => 1, 'fields' => ['name' => 'Samsung Galaxy', 'description' => 'Compatible with Apple iPhone accessories']],
            ['id' => 2, 'fields' => ['name' => 'Apple iPhone 16', 'description' => 'Flagship smartphone']],
            ['id' => 3, 'fields' => ['name' => 'iPhones Case', 'description' => 'Protective shell']],
            ['id' => 4, 'fields' => ['name' => 'Microarchtiecture Guide', 'description' => 'Hardware']],
            ['id' => 5, 'fields' => ['name' => 'Hardware Guide', 'description' => 'Microarchtiecture details']],
        ];
        for ($i = 10; $i < 170; $i++) {
            $seg0[] = ($i % 2 === 0)
                ? ['id' => $i, 'fields' => ['name' => "Samsung Charger {$i}", 'description' => 'Compatible with Apple iPhone']]
                : ['id' => $i, 'fields' => ['name' => "Apple iPhone Model {$i}", 'description' => 'Standard case']];
        }
        $engine->indexBatch('fuzzy_fields', $seg0);
        $engine->commit('fuzzy_fields');

        // Segment 1: triggers multi-segment fuzzy merge + >256 sequential doc_blocks cursor
        $seg1 = [];
        for ($i = 170; $i < 330; $i++) {
            $seg1[] = ($i % 2 === 0)
                ? ['id' => $i, 'fields' => ['name' => "Pixel Dock {$i}", 'description' => 'Works with Apple iPhone']]
                : ['id' => $i, 'fields' => ['name' => "Apple iPhone Pro {$i}", 'description' => 'Retail box']];
        }
        $engine->indexBatch('fuzzy_fields', $seg1);
        $engine->commit('fuzzy_fields');

        $expectedNameD1 = ['2'];
        $expectedDescD1 = ['1'];
        for ($i = 10; $i < 330; $i++) {
            if ($i % 2 === 1) {
                $expectedNameD1[] = (string) $i;
            } else {
                $expectedDescD1[] = (string) $i;
            }
        }
        $expectedNameD2 = $expectedNameD1;
        $expectedNameD2[] = '3';
        sort($expectedNameD1, SORT_NATURAL);
        sort($expectedNameD2, SORT_NATURAL);
        sort($expectedDescD1, SORT_NATURAL);

        $assertParity = function () use ($engine, $expectedNameD1, $expectedNameD2, $expectedDescD1): void {
            $r1 = $engine->fuzzy('fuzzy_fields', 'iphoen', ['name'], 1, 500);
            $this->assertSame(count($expectedNameD1), $r1['total_candidates']);
            $actual1 = $r1['ids'];
            sort($actual1, SORT_NATURAL);
            $this->assertSame($expectedNameD1, $actual1);
            $this->assertNotContains('1', $r1['ids']);

            $r0 = $engine->fuzzy('fuzzy_fields', 'iphone', ['name'], 0, 500);
            $this->assertSame(count($expectedNameD1), $r0['total_candidates']);
            $this->assertNotContains('1', $r0['ids']);

            $r2 = $engine->fuzzy('fuzzy_fields', 'iphoen', ['name'], 2, 500);
            $this->assertSame(count($expectedNameD2), $r2['total_candidates']);
            $actual2 = $r2['ids'];
            sort($actual2, SORT_NATURAL);
            $this->assertSame($expectedNameD2, $actual2);
            $this->assertNotContains('1', $r2['ids']);

            $rm = $engine->fuzzy('fuzzy_fields', 'apple iphoen', ['name'], 1, 500);
            $this->assertSame(count($expectedNameD1), $rm['total_candidates']);
            $this->assertNotContains('1', $rm['ids']);

            $rp = $engine->fuzzy('fuzzy_fields', 'microarchitecture', ['name'], 2, 10);
            $this->assertSame(['4'], $rp['ids']);

            $rd = $engine->fuzzy('fuzzy_fields', 'iphoen', ['description'], 1, 500);
            $this->assertSame(count($expectedDescD1), $rd['total_candidates']);
            $actualD = $rd['ids'];
            sort($actualD, SORT_NATURAL);
            $this->assertSame($expectedDescD1, $actualD);
        };

        $assertParity();
        $engine->compact('fuzzy_fields');
        $assertParity();

        // Single-term fuzzy top-K must be deterministic (natural external ID order) before/after compaction
        $top3 = $engine->fuzzy('fuzzy_fields', 'iphoen', ['name'], 1, 3);
        $this->assertSame(['2', '11', '13'], $top3['ids']);
        $this->assertSame(count($expectedNameD1), $top3['total_candidates']);

        $stats = $engine->stats('fuzzy_fields');
        $this->assertArrayHasKey('worker_cached_maps', $stats);
        $this->assertArrayHasKey('map_epoch', $stats);
    }

    public function test_mixed_external_ids_sort_with_strict_total_order_pre_and_post_compaction(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $fs = ['created_at' => 'integer'];
        $ss = ['created_at' => 'integer'];

        // Include the classic cycle trio ("2", "10", "1a") plus zero-padded and alpha IDs
        $engine->indexBatch('mixed_ids', [
            ['id' => '1a', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
            ['id' => '10', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
            ['id' => '2b', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
        ], $fs, $ss);
        $engine->commit('mixed_ids');

        $engine->indexBatch('mixed_ids', [
            ['id' => '2', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
            ['id' => '01', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
            ['id' => '1', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
            ['id' => '100', 'fields' => ['title' => 'item'], 'filters' => ['created_at' => 100], 'sorts' => ['created_at' => 100]],
        ], $fs, $ss);
        $engine->commit('mixed_ids');

        $expected = ['01', '1', '2', '10', '100', '1a', '2b'];
        $verify = function () use ($engine, $expected): void {
            $res = $engine->search('mixed_ids', 'item', 'contains', [], 20, [], false, [['field' => 'created_at', 'direction' => 'desc']], 0, true);
            $this->assertSame($expected, $res['ids']);
        };

        $verify();
        $engine->compact('mixed_ids');
        $verify();
    }

    public function test_multimatch_fuzzy_d2_field_restriction_and_bounded_counting_parity(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $docs = [];
        // Multi-match dictionary terms for "iphoen" d=2: "iphone" (d=1), "phone" (d=2), "iphones" (d=2)
        for ($i = 1; $i <= 400; $i++) {
            if ($i % 20 === 0) {
                $docs[] = ['id' => $i, 'fields' => ['name' => "Apple iPhone {$i}", 'description' => 'Smartphone']];
            } elseif ($i % 20 === 10) {
                $docs[] = ['id' => $i, 'fields' => ['name' => "Generic Phone {$i}", 'description' => 'Accessory']];
            } else {
                $docs[] = ['id' => $i, 'fields' => ['name' => "Samsung Gadget {$i}", 'description' => 'Compatible with Apple iPhone and phone cases']];
            }
        }
        $engine->indexBatch('fuzzy_d2_multi', $docs);
        $engine->commit('fuzzy_d2_multi');

        $verify = function () use ($engine): void {
            // Exact 20 "iphone" (higher score) + 20 "phone" (lower score) = 40 matches in name only
            $res = $engine->fuzzy('fuzzy_d2_multi', 'iphoen', ['name'], 2, 50);
            $this->assertSame(40, $res['total_candidates']);
            $this->assertSame(40, count($res['ids']));
            $this->assertArrayHasKey('diagnostics', $res);
            $this->assertSame('multi_term_dict_field_seq', $res['diagnostics']['execution_path']);
            $this->assertSame(['name'], $res['diagnostics']['requested_fields']);
            $this->assertSame(2, $res['diagnostics']['max_distance']);
            $this->assertSame(40, $res['diagnostics']['verified_count']);
            // First 20 must all be distance-1 ("iphone", divisible by 20)
            for ($k = 0; $k < 20; $k++) {
                $this->assertSame(0, ((int) $res['ids'][$k]) % 20);
            }
            // Next 20 must all be distance-2 ("phone", mod 20 === 10)
            for ($k = 20; $k < 40; $k++) {
                $this->assertSame(10, ((int) $res['ids'][$k]) % 20);
            }

            // Bounded & none count modes must return identical page IDs to exact mode
            $exact = $engine->search('fuzzy_d2_multi', 'dget', 'contains', [], 10, [], false, [], 0, true, false, [], 'exact');
            $bounded = $engine->search('fuzzy_d2_multi', 'dget', 'contains', [], 10, [], false, [], 0, true, false, [], 'bounded', 50);
            $none = $engine->search('fuzzy_d2_multi', 'dget', 'contains', [], 10, [], false, [], 0, true, false, [], 'none');
            $this->assertSame($exact['ids'], $bounded['ids']);
            $this->assertSame($exact['ids'], $none['ids']);
            $this->assertSame(50, $bounded['total_candidates']);
        };

        $verify();
        $engine->compact('fuzzy_d2_multi');
        $verify();
    }

    public function test_deterministic_tie_breaking_across_segments_and_compaction(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $filterSchema = ['created_at' => 'integer'];
        $sortSchema = ['created_at' => 'integer'];

        // Deliberately scatter numeric IDs across 3 segments with identical created_at
        $engine->indexBatch('det_sort', [
            ['id' => 20, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
            ['id' => 3, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
        ], $filterSchema, $sortSchema);
        $engine->commit('det_sort');

        $engine->indexBatch('det_sort', [
            ['id' => 10, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
            ['id' => 1, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
        ], $filterSchema, $sortSchema);
        $engine->commit('det_sort');

        $engine->indexBatch('det_sort', [
            ['id' => 12, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
            ['id' => 2, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000000], 'sorts' => ['created_at' => 1700000000]],
            ['id' => 99, 'fields' => ['title' => 'widget'], 'filters' => ['created_at' => 1700000500], 'sorts' => ['created_at' => 1700000500]],
        ], $filterSchema, $sortSchema);
        $engine->commit('det_sort');

        $expected = ['99', '1', '2', '3', '10', '12', '20'];

        $check = function () use ($engine, $expected): void {
            $all = $engine->search('det_sort', 'widget', 'contains', [], 20, [], true, [['field' => 'created_at', 'direction' => 'desc']]);
            $this->assertSame($expected, $all['ids']);

            $p1 = $engine->search('det_sort', 'widget', 'contains', [], 2, [], true, [['field' => 'created_at', 'direction' => 'desc']], 0, true);
            $p2 = $engine->search('det_sort', 'widget', 'contains', [], 2, [], true, [['field' => 'created_at', 'direction' => 'desc']], 2, true);
            $p3 = $engine->search('det_sort', 'widget', 'contains', [], 2, [], true, [['field' => 'created_at', 'direction' => 'desc']], 4, true);
            $p4 = $engine->search('det_sort', 'widget', 'contains', [], 2, [], true, [['field' => 'created_at', 'direction' => 'desc']], 6, true);
            $this->assertSame($expected, [...$p1['ids'], ...$p2['ids'], ...$p3['ids'], ...$p4['ids']]);
        };

        $check();
        $engine->compact('det_sort');
        $check();
    }

    public function test_candidate_driven_numeric_range_and_boolean_filters_match_reference(): void
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, 5000));
        $filterSchema = [
            'in_stock' => 'boolean',
            'category_id' => 'integer',
            'price' => 'float',
        ];
        $sortSchema = ['price' => 'float'];

        $rows = [];
        for ($i = 1; $i <= 1200; $i++) {
            $row = [
                'id' => $i,
                'fields' => ['name' => ($i % 3 === 0 ? "Apple iPhone {$i}" : "Samsung Case {$i}")],
                'filters' => [
                    'in_stock' => ($i % 2 === 0),
                    'category_id' => ($i % 15),
                    'price' => round((($i * 37) % 1000) + 0.50, 2),
                ],
                'sorts' => ['price' => round((($i * 37) % 1000) + 0.50, 2)],
            ];
            $rows[] = $row;
        }
        $engine->indexBatch('range_opt', array_slice($rows, 0, 600), $filterSchema, $sortSchema);
        $engine->commit('range_opt');
        $engine->indexBatch('range_opt', array_slice($rows, 600), $filterSchema, $sortSchema);
        $engine->commit('range_opt');

        $combinedFilter = [
            'op' => 'and',
            'clauses' => [
                ['field' => 'in_stock', 'op' => 'eq', 'value' => true],
                ['field' => 'category_id', 'op' => 'eq', 'value' => 6],
                ['field' => 'price', 'op' => 'range', 'max' => 500.0],
            ],
        ];
        $expectedQuery = array_values(array_filter(
            $rows,
            static fn (array $r): bool => str_contains($r['fields']['name'], 'iPhone')
                && $r['filters']['in_stock'] === true
                && $r['filters']['category_id'] === 6
                && $r['filters']['price'] <= 500.0
        ));
        usort($expectedQuery, static fn (array $a, array $b): int => ($a['filters']['price'] <=> $b['filters']['price']) ?: ($a['id'] <=> $b['id']));
        $expectedQueryIds = array_map(static fn (array $r): string => (string) $r['id'], $expectedQuery);

        $expectedEmpty = array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['filters']['in_stock'] === true
                && $r['filters']['category_id'] === 6
                && $r['filters']['price'] <= 500.0
        ));
        usort($expectedEmpty, static fn (array $a, array $b): int => ($a['filters']['price'] <=> $b['filters']['price']) ?: ($a['id'] <=> $b['id']));
        $expectedEmptyIds = array_map(static fn (array $r): string => (string) $r['id'], $expectedEmpty);

        $verify = function () use ($engine, $combinedFilter, $expectedQueryIds, $expectedEmptyIds, $rows): void {
            $rq = $engine->search('range_opt', 'iphone', 'contains', ['name'], 200, $combinedFilter, true, [['field' => 'price', 'direction' => 'asc']]);
            $this->assertSame($expectedQueryIds, $rq['ids']);
            $this->assertSame(count($expectedQueryIds), $rq['total_candidates']);

            $re = $engine->search('range_opt', '', 'contains', [], 200, $combinedFilter, true, [['field' => 'price', 'direction' => 'asc']]);
            $this->assertSame($expectedEmptyIds, $re['ids']);
            $this->assertSame(count($expectedEmptyIds), $re['total_candidates']);

            // Wide standalone range (>= 1024 matches triggers O(N) bitset scatter path)
            $rw = $engine->search('range_opt', '', 'contains', [], 2000, ['field' => 'price', 'op' => 'range', 'min' => 50.0, 'max' => 950.0], false, [], 0, true);
            $expectedWide = array_values(array_filter(
                $rows,
                static fn (array $r): bool => $r['filters']['price'] >= 50.0 && $r['filters']['price'] <= 950.0
            ));
            $this->assertSame(count($expectedWide), $rw['total_candidates']);
        };

        $verify();
        $engine->compact('range_opt');
        $verify();
    }

    private function startDaemon(string $binary): void
    {
        $cmd = escapeshellarg($binary).' --socket '.escapeshellarg($this->socketPath).' --index-path '.escapeshellarg($this->indexPath);
        $spec = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->tempDir.'/daemon.out', 'w'],
            2 => ['file', $this->tempDir.'/daemon.err', 'w'],
        ];

        $this->proc = proc_open($cmd, $spec, $pipes);
        $this->assertIsResource($this->proc);

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            if (file_exists($this->socketPath)) {
                $engine = new SocketEngine(new SocketConnection($this->socketPath, 500));
                if ($engine->isAvailable()) {
                    return;
                }
            }
            usleep(25000);
        }

        $this->fail('fastsearchd did not become ready in time.');
    }

    private function stopDaemon(): void
    {
        if (is_resource($this->proc)) {
            $status = proc_get_status($this->proc);
            if ($status['running']) {
                proc_terminate($this->proc);
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline) {
                    $st = proc_get_status($this->proc);
                    if (! $st['running']) {
                        break;
                    }
                    usleep(25000);
                }
            }
            @proc_close($this->proc);
            $this->proc = null;
        }
    }

    private function removeDir(string $dir): void
    {
        $items = @scandir($dir);
        if (! is_array($items)) {
            return;
        }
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
