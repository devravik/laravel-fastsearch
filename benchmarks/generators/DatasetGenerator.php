<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Benchmarks\Generators;

/**
 * Deterministic, streaming dataset generator for M13 scalability benchmarks.
 *
 * Yields batches of realistic records (names, emails, SKUs, descriptions)
 * without holding the full dataset in PHP memory, while injecting known
 * needle records at deterministic intervals for exact parity verification.
 */
final class DatasetGenerator
{
    private const FIRST_NAMES = [
        'Aarav', 'Sophia', 'Liam', 'Olivia', 'Noah', 'Emma', 'Ethan', 'Mia',
        'Lucas', 'Amelia', 'Mason', 'Harper', 'Elijah', 'Evelyn', 'Logan', 'Abigail',
        'Jacob', 'Emily', 'Michael', 'Elizabeth', 'Daniel', 'Mila', 'Henry', 'Ella',
        'Jackson', 'Avery', 'Sebastian', 'Sofia', 'Aiden', 'Camila', 'Matthew', 'Aria',
    ];

    private const LAST_NAMES = [
        'Patel', 'Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller',
        'Davis', 'Rodriguez', 'Martinez', 'Hernandez', 'Lopez', 'Gonzalez', 'Wilson', 'Anderson',
        'Thomas', 'Taylor', 'Moore', 'Jackson', 'Martin', 'Lee', 'Perez', 'Thompson',
        'White', 'Harris', 'Sanchez', 'Clark', 'Ramirez', 'Lewis', 'Robinson', 'Walker',
    ];

    private const DOMAINS = [
        'acme.io', 'nordic.dev', 'helios.co', 'vanguard.org', 'vertex.net',
        'apexcloud.com', 'solstice.ai', 'nimbus.app', 'meridian.tech', 'quasar.systems',
    ];

    private const BRANDS = [
        'Acme', 'Nordic', 'Helios', 'Vanguard', 'Vertex',
        'Apex', 'Solstice', 'Nimbus', 'Meridian', 'Quasar',
    ];

    private const CATEGORIES = [
        'Widget', 'Gadget', 'Sensor', 'Router', 'Keyboard',
        'Monitor', 'Speaker', 'Charger', 'Adapter', 'Scanner',
    ];

    private const ADJECTIVES = [
        'Compact', 'Industrial', 'Wireless', 'Precision', 'Modular',
        'Rugged', 'Portable', 'Enterprise', 'Silent', 'High-Efficiency',
    ];

    public function __construct(
        private readonly int $totalDocs,
        private readonly int $seed = 20270101,
    ) {}

    /**
     * @return \Generator<int, array<int, array{id: string, fields: array<string, string>}>>
     */
    public function batches(int $batchSize = 5000): \Generator
    {
        $batch = [];
        for ($i = 1; $i <= $this->totalDocs; $i++) {
            $batch[] = $this->recordForId($i);
            if (count($batch) >= $batchSize) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @return array{id: string, fields: array<string, string>}
     */
    public function recordForId(int $id): array
    {
        // Deterministic needle records at fixed IDs for exact parity verification
        if ($this->isNeedleId($id)) {
            return [
                'id' => (string) $id,
                'fields' => [
                    'name' => "Apple iPhone 16 Pro Edition {$id}",
                    'email' => "vip.iphone.{$id}@apple-partner.example",
                    'sku' => "APL-IP16-{$id}",
                    'description' => 'Titanium flagship smartphone with OLED display and aerospace chassis',
                ],
            ];
        }

        // Deterministic LCG mixing for realistic distribution without mt_rand state interference
        $h = (($id * 2654435761) ^ $this->seed) & 0x7FFFFFFF;
        $first = self::FIRST_NAMES[$h % count(self::FIRST_NAMES)];
        $last = self::LAST_NAMES[($h >> 5) % count(self::LAST_NAMES)];
        $domain = self::DOMAINS[($h >> 10) % count(self::DOMAINS)];
        $brand = self::BRANDS[($h >> 14) % count(self::BRANDS)];
        $cat = self::CATEGORIES[($h >> 18) % count(self::CATEGORIES)];
        $adj = self::ADJECTIVES[($h >> 22) % count(self::ADJECTIVES)];

        return [
            'id' => (string) $id,
            'fields' => [
                'name' => "{$first} {$last} {$brand} {$cat} {$id}",
                'email' => strtolower("{$first}.{$last}.{$id}@{$domain}"),
                'sku' => sprintf('SKU-%s-%07d', strtoupper(substr($brand, 0, 3)), $id),
                'description' => "{$adj} {$brand} {$cat} unit #{$id} engineered for continuous production workloads",
            ],
        ];
    }

    /**
     * Expected matching IDs for each parity probe query.
     *
     * @return array<string, array<int, string>>
     */
    public function expectedParityIds(): array
    {
        $iphoneIds = [];
        $titaniumIds = [];
        foreach ($this->needleIds() as $id) {
            $iphoneIds[] = (string) $id;
            $titaniumIds[] = (string) $id;
        }
        sort($iphoneIds, SORT_NATURAL);
        sort($titaniumIds, SORT_NATURAL);

        $exactSkuId = null;
        foreach ($this->needleIds() as $id) {
            $exactSkuId = (string) $id;
            break;
        }

        $result = [
            'iphone' => $iphoneIds,
            'titanium' => $titaniumIds,
        ];
        if ($exactSkuId !== null) {
            $result["apl-ip16-{$exactSkuId}"] = [$exactSkuId];
        }

        return $result;
    }

    /**
     * @return array<int, int>
     */
    private function needleIds(): array
    {
        $candidates = [1337, 4242, 8888, 75000, 250000, 500000, 999999, 2500000, 5000000, 9999999];
        $ids = [];
        foreach ($candidates as $id) {
            if ($id <= $this->totalDocs) {
                $ids[] = $id;
            }
        }
        if ($ids === [] && $this->totalDocs >= 1) {
            $ids[] = 1;
        }

        return $ids;
    }

    private function isNeedleId(int $id): bool
    {
        return in_array($id, $this->needleIds(), true);
    }
}
