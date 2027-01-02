<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Scout;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use Illuminate\Database\Eloquent\Model;

/**
 * Resolves index name and typed filter/sort schemas for Laravel Scout models.
 */
final class ScoutIndexSettings
{
    /**
     * @param  array<string, mixed>  $scoutConfig
     */
    public function __construct(
        private readonly array $scoutConfig = [],
    ) {}

    public function indexNameFor(Model $model): string
    {
        $raw = method_exists($model, 'searchableAs')
            ? (string) $model->searchableAs()
            : $model->getTable();

        $normalized = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]+/', '_', $raw));
        $trimmed = trim($normalized, '_-');
        $name = $trimmed !== '' ? $trimmed : 'default';
        ProtocolFrame::validateIndexName($name);

        return $name;
    }

    /**
     * @return array{filter_schema: array<string, string>, sort_schema: array<string, string>, stored: array<int, string>, searchable: array<int, string>}
     */
    public function schemaFor(Model $model, string $indexName): array
    {
        $settings = $this->indexSettingsFor($indexName);
        $filterable = $this->normalizeTyped($settings['filterableAttributes'] ?? $settings['filterable'] ?? []);
        $sortable = $this->normalizeTyped($settings['sortableAttributes'] ?? $settings['sortable'] ?? [], $filterable);
        $stored = is_array($settings['storedAttributes'] ?? $settings['stored'] ?? null)
            ? array_values(array_filter(array_map('strval', $settings['storedAttributes'] ?? $settings['stored'] ?? [])))
            : [];
        $searchable = is_array($settings['searchableAttributes'] ?? $settings['searchable'] ?? null)
            ? array_values(array_filter(array_map('strval', $settings['searchableAttributes'] ?? $settings['searchable'] ?? [])))
            : [];

        return [
            'filter_schema' => $filterable,
            'sort_schema' => $sortable,
            'stored' => $stored,
            'searchable' => $searchable,
        ];
    }

    /**
     * @return array{require_tenant: bool, tenant_column: string}
     */
    public function tenantConfigFor(Model $model, string $indexName): array
    {
        if (method_exists($model, 'fastSearchConfiguration')) {
            /** @var array<string, mixed> $modelCfg */
            $modelCfg = $model->fastSearchConfiguration();
            if (array_key_exists('require_tenant', $modelCfg) || array_key_exists('tenant_column', $modelCfg)) {
                return [
                    'require_tenant' => (bool) ($modelCfg['require_tenant'] ?? false),
                    'tenant_column' => is_string($modelCfg['tenant_column'] ?? null) && $modelCfg['tenant_column'] !== ''
                        ? $modelCfg['tenant_column']
                        : 'tenant_id',
                ];
            }
        }

        $settings = $this->indexSettingsFor($indexName);

        return [
            'require_tenant' => (bool) ($settings['require_tenant'] ?? false),
            'tenant_column' => is_string($settings['tenant_column'] ?? null) && $settings['tenant_column'] !== ''
                ? $settings['tenant_column']
                : 'tenant_id',
        ];
    }

    /**
     * @return array{max_total_hits: ?int, count_mode: string}
     */
    public function paginationFor(string $indexName): array
    {
        $settings = $this->indexSettingsFor($indexName);
        $pagination = is_array($settings['pagination'] ?? null) ? $settings['pagination'] : [];

        $rawMax = $pagination['maxTotalHits'] ?? $pagination['max_total_hits'] ?? null;
        if ($rawMax === null && function_exists('config')) {
            $rawMax = config('fastsearch.pagination.max_total_hits');
        }
        $maxTotalHits = is_int($rawMax) || (is_string($rawMax) && is_numeric($rawMax))
            ? max(1, (int) $rawMax)
            : null;

        $rawMode = $pagination['countMode'] ?? $pagination['count_mode'] ?? null;
        if (! is_string($rawMode) && function_exists('config')) {
            $cfgMode = config('fastsearch.pagination.count_mode', 'exact');
            $rawMode = is_string($cfgMode) ? $cfgMode : 'exact';
        }
        $countMode = in_array($rawMode, ['exact', 'bounded', 'none'], true) ? $rawMode : 'exact';

        return [
            'max_total_hits' => $maxTotalHits,
            'count_mode' => $countMode,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function indexSettingsFor(string $indexName): array
    {
        $fastsearch = $this->scoutConfig['fastsearch']['index-settings'][$indexName] ?? null;
        if (is_array($fastsearch)) {
            return $fastsearch;
        }

        $meili = $this->scoutConfig['meilisearch']['index-settings'][$indexName] ?? null;
        if (is_array($meili)) {
            return $meili;
        }

        return [];
    }

    /**
     * @param  array<string, string>  $fallbackTypes
     * @return array<string, string>
     */
    private function normalizeTyped(mixed $raw, array $fallbackTypes = []): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $k => $v) {
            if (is_int($k) && is_string($v) && trim($v) !== '') {
                $col = trim($v);
                $out[$col] = $fallbackTypes[$col] ?? 'string';
            } elseif (is_string($k) && is_string($v) && trim($k) !== '') {
                $out[trim($k)] = strtolower(trim($v));
            }
        }

        return $out;
    }
}
