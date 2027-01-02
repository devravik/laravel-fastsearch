<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Tests\Unit;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Facades\FastSearch;
use DevRavik\FastSearch\Scout\ScoutIndexSettings;
use DevRavik\FastSearch\Scout\ScoutModelMapper;
use DevRavik\FastSearch\Tests\Fixtures\FakeEngine;
use DevRavik\FastSearch\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;

final class TimezoneNormalizationTest extends TestCase
{
    private string $originalTimezone;

    private FakeEngine $fakeEngine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalTimezone = date_default_timezone_get();
        $this->fakeEngine = new FakeEngine;
        $this->app->instance(EngineInterface::class, $this->fakeEngine);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
        parent::tearDown();
    }

    public function test_iso8601_and_carbon_instants_normalize_identically_across_timezones(): void
    {
        $expectedInstant = (new DateTimeImmutable('2026-12-03T00:00:00+05:30'))->getTimestamp();
        $utcEquivalent = '2026-12-02T18:30:00Z';
        $istIso = '2026-12-03T00:00:00+05:30';
        $carbonIst = CarbonImmutable::parse($istIso);

        $scoutMapper = new ScoutModelMapper(new ScoutIndexSettings([
            'fastsearch' => [
                'index-settings' => [
                    'products' => [
                        'filterableAttributes' => ['created_at' => 'datetime'],
                    ],
                ],
            ],
        ]));

        foreach (['UTC', 'Asia/Kolkata', 'America/New_York'] as $tz) {
            date_default_timezone_set($tz);

            $this->fakeEngine->forcedSearchIds = ['1'];
            FastSearch::index('products')
                ->search('')
                ->whereBetween('created_at', [$istIso, $carbonIst])
                ->get(10);
            $this->assertSame($expectedInstant, $this->fakeEngine->lastSearchFilters['min'] ?? null);
            $this->assertSame($expectedInstant, $this->fakeEngine->lastSearchFilters['max'] ?? null);

            FastSearch::index('products')
                ->search('')
                ->where('created_at', '>=', $utcEquivalent)
                ->get(10);
            $this->assertSame($expectedInstant, $this->fakeEngine->lastSearchFilters['min'] ?? null);

            $doc = $scoutMapper->map(new class($carbonIst) extends Model
            {
                public function __construct(private readonly CarbonImmutable $dt)
                {
                    parent::__construct();
                }

                public function getKey(): mixed
                {
                    return 1;
                }

                /** @return array<string, mixed> */
                public function toSearchableArray(): array
                {
                    return ['id' => 1, 'created_at' => $this->dt];
                }
            }, 'products');

            $this->assertSame($expectedInstant, $doc['filters']['created_at'] ?? null);
        }
    }

    public function test_naive_midnight_and_dst_datetimes_follow_configured_php_timezone_consistently(): void
    {
        $scoutMapper = new ScoutModelMapper(new ScoutIndexSettings([
            'fastsearch' => [
                'index-settings' => [
                    'products' => [
                        'filterableAttributes' => ['created_at' => 'datetime'],
                    ],
                ],
            ],
        ]));

        foreach (['UTC', 'Asia/Kolkata', 'America/New_York'] as $tz) {
            date_default_timezone_set($tz);
            $naiveMidnight = '2026-03-08 00:00:00';
            $expected = (new DateTimeImmutable($naiveMidnight, new DateTimeZone($tz)))->getTimestamp();

            $this->fakeEngine->forcedSearchIds = ['1'];
            FastSearch::index('products')
                ->search('')
                ->where('created_at', '>=', $naiveMidnight)
                ->get(10);
            $this->assertSame($expected, $this->fakeEngine->lastSearchFilters['min'] ?? null);

            $doc = $scoutMapper->map(new class($naiveMidnight) extends Model
            {
                public function __construct(private readonly string $dt)
                {
                    parent::__construct();
                }

                public function getKey(): mixed
                {
                    return 1;
                }

                /** @return array<string, mixed> */
                public function toSearchableArray(): array
                {
                    return ['id' => 1, 'created_at' => $this->dt];
                }
            }, 'products');

            $this->assertSame($expected, $doc['filters']['created_at'] ?? null);
        }
    }
}
