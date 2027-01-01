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
     * @return array{filter_schema: array<string, string>, sort_schema: array<string, string>, stored: array<int, string>}
     */
    public function schemaFor(Model $model, string $indexName): array
    {
        $settings = $this->indexSettingsFor($indexName);
        $filterable = $this->normalizeTyped($settings['filterableAttributes'] ?? $settings['filterable'] ?? []);
        $sortable = $this->normalizeTyped($settings['sortableAttributes'] ?? $settings['sortable'] ?? [], $filterable);
        $stored = is_array($settings['storedAttributes'] ?? $settings['stored'] ?? null)
            ? array_values(array_filter(array_map('strval', $settings['storedAttributes'] ?? $settings['stored'] ?? [])))
            : [];

        return [
            'filter_schema' => $filterable,
            'sort_schema' => $sortable,
            'stored' => $stored,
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
