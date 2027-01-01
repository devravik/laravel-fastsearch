<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Synchronization;

use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Indexing\ModelRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Installs, inspects, and removes MySQL triggers that capture bulk and direct SQL writes (FS-175).
 */
final readonly class TriggerManager
{
    public function __construct(
        private ModelRegistry $registry,
    ) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @return array{table: string, index: string, installed: array<int, string>, missing: array<int, string>}
     */
    public function inspect(string $modelClass): array
    {
        $model = new $modelClass;
        $connection = $model->getConnection();
        $this->assertSupportedConnection($connection);

        $table = $model->getTable();
        $indexName = $this->registry->indexNameFor($modelClass);
        $expected = $this->triggerNames($table);
        $existing = $this->existingTriggerNames($connection, $table);

        return [
            'table' => $table,
            'index' => $indexName,
            'installed' => array_values(array_intersect($expected, $existing)),
            'missing' => array_values(array_diff($expected, $existing)),
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return array{table: string, index: string, triggers: array<int, string>}
     */
    public function install(string $modelClass): array
    {
        $model = new $modelClass;
        $connection = $model->getConnection();
        $this->assertSupportedConnection($connection);

        if (! Schema::connection($connection->getName())->hasTable(ChangeRepository::TABLE)) {
            throw new FastSearchException(sprintf(
                'Outbox table "%s" does not exist. Run php artisan migrate before installing triggers.',
                ChangeRepository::TABLE,
            ));
        }

        $table = $model->getTable();
        $keyName = $model->getKeyName();
        $indexName = $this->registry->indexNameFor($modelClass);
        $names = $this->triggerNames($table);

        $this->remove($modelClass);

        $quotedTable = $this->quoteIdentifier($table);
        $quotedKey = $this->quoteIdentifier($keyName);
        $quotedOutbox = $this->quoteIdentifier(ChangeRepository::TABLE);
        $escapedIndex = str_replace("'", "''", $indexName);

        foreach ([
            ['name' => $names[0], 'event' => 'INSERT', 'row' => 'NEW', 'op' => ChangeRepository::OP_UPSERT],
            ['name' => $names[1], 'event' => 'UPDATE', 'row' => 'NEW', 'op' => ChangeRepository::OP_UPSERT],
            ['name' => $names[2], 'event' => 'DELETE', 'row' => 'OLD', 'op' => ChangeRepository::OP_DELETE],
        ] as $spec) {
            $triggerName = $this->quoteIdentifier($spec['name']);
            $sql = sprintf(
                "CREATE TRIGGER %s AFTER %s ON %s FOR EACH ROW INSERT INTO %s (index_name, record_id, operation, attempts, last_error, created_at) VALUES ('%s', CAST(%s.%s AS CHAR), '%s', 0, NULL, UTC_TIMESTAMP())",
                $triggerName,
                $spec['event'],
                $quotedTable,
                $quotedOutbox,
                $escapedIndex,
                $spec['row'],
                $quotedKey,
                $spec['op'],
            );
            try {
                /** @phpstan-ignore argument.type */
                $connection->unprepared($sql);
            } catch (\Throwable $e) {
                if (str_contains($e->getMessage(), '1419') || str_contains(strtolower($e->getMessage()), 'log_bin_trust_function_creators')) {
                    throw new FastSearchException(
                        'MySQL binary logging prevented trigger creation (error 1419). Grant TRIGGER/SUPER privileges or enable log_bin_trust_function_creators=1.',
                        0,
                        $e,
                    );
                }

                throw $e;
            }
        }

        return [
            'table' => $table,
            'index' => $indexName,
            'triggers' => $names,
        ];
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return array{table: string, removed: array<int, string>}
     */
    public function remove(string $modelClass): array
    {
        $model = new $modelClass;
        $connection = $model->getConnection();
        $this->assertSupportedConnection($connection);

        $table = $model->getTable();
        $names = $this->triggerNames($table);

        foreach ($names as $name) {
            /** @phpstan-ignore argument.type */
            $connection->unprepared('DROP TRIGGER IF EXISTS '.$this->quoteIdentifier($name));
        }

        return [
            'table' => $table,
            'removed' => $names,
        ];
    }

    /**
     * @return array<int, string>
     */
    public function triggerNames(string $table): array
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9_]+/', '_', $table) ?: 'table';
        $base = substr('fs_'.$sanitized, 0, 58);

        return [
            $base.'_ai',
            $base.'_au',
            $base.'_ad',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function existingTriggerNames(Connection $connection, string $table): array
    {
        $database = $connection->getDatabaseName();
        $rows = $connection->select(
            'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? AND EVENT_OBJECT_TABLE = ?',
            [$database, $table],
        );

        $names = [];
        foreach ($rows as $row) {
            if (isset($row->TRIGGER_NAME) && is_string($row->TRIGGER_NAME)) {
                $names[] = $row->TRIGGER_NAME;
            }
        }

        return $names;
    }

    private function assertSupportedConnection(Connection $connection): void
    {
        $driver = $connection->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new FastSearchException(sprintf(
                'Database triggers are supported on MySQL/MariaDB connections only (got "%s").',
                $driver,
            ));
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
