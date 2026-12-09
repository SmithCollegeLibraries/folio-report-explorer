<?php

namespace app\services;

final class LibraryUseMigrationRecognitionService
{
    private const MIGRATION = '080_library_use_tables.sql';

    private const TABLES = [
        'library_use_places' => [
            'columns' => [
                'source' => ['varchar(32)', 'NO', null, ''], 'place_key' => ['varchar(64)', 'NO', null, ''],
                'name' => ['varchar(255)', 'NO', null, ''], 'parent_key' => ['varchar(64)', 'YES', null, ''],
                'capacity' => ['int', 'YES', null, ''], 'vendor_status' => ['varchar(32)', 'YES', null, ''],
                'is_selected' => ['tinyint(1)', 'NO', '0', ''], 'is_aggregate_unstable' => ['tinyint(1)', 'NO', '0', ''],
                'updated_at' => ['datetime', 'NO', null, ''],
            ],
            'indexes' => ['PRIMARY' => [['source', 'place_key'], true]], 'foreign_keys' => [],
        ],
        'library_use_sync_settings' => [
            'columns' => [
                'source' => ['varchar(32)', 'NO', null, ''], 'backfill_from' => ['date', 'YES', null, ''],
                'updated_at' => ['datetime', 'NO', null, ''],
            ],
            'indexes' => ['PRIMARY' => [['source'], true]], 'foreign_keys' => [],
        ],
        'library_use_imports' => [
            'columns' => [
                'id' => ['int unsigned', 'NO', null, 'auto_increment'], 'source' => ['varchar(32)', 'NO', null, ''],
                'place_key' => ['varchar(64)', 'NO', null, ''], 'kind' => ["enum('sync','backfill','file')", 'NO', null, ''],
                'range_start' => ['date', 'NO', null, ''], 'range_end' => ['date', 'NO', null, ''],
                'status' => ["enum('running','ok','failed')", 'NO', 'running', ''], 'rows_written' => ['int', 'NO', '0', ''],
                'error_message' => ['varchar(1000)', 'YES', null, ''], 'started_by_user_id' => ['int', 'YES', null, ''],
                'started_at' => ['datetime', 'NO', null, ''], 'finished_at' => ['datetime', 'YES', null, ''],
            ],
            'indexes' => [
                'PRIMARY' => [['id'], true],
                'idx_library_use_imports_progress' => [['source', 'place_key', 'kind', 'status', 'range_start'], false],
            ],
            'foreign_keys' => [
                'fk_library_use_imports_user' => [['started_by_user_id'], 'users', ['id'], 'SET NULL'],
            ],
        ],
        'library_use_counts' => [
            'columns' => [
                'source' => ['varchar(32)', 'NO', null, ''], 'metric' => ['varchar(48)', 'NO', null, ''],
                'place_key' => ['varchar(64)', 'NO', null, ''], 'grain' => ["enum('hour','day')", 'NO', null, ''],
                'period_start' => ['datetime', 'NO', null, ''], 'value' => ['decimal(14,4)', 'NO', null, ''],
                'import_id' => ['int unsigned', 'NO', null, ''],
            ],
            'indexes' => [
                'PRIMARY' => [['source', 'metric', 'place_key', 'grain', 'period_start'], true],
                'idx_library_use_counts_place' => [['source', 'place_key', 'grain', 'period_start'], false],
            ],
            'foreign_keys' => [
                'fk_library_use_counts_import' => [['import_id'], 'library_use_imports', ['id'], 'RESTRICT'],
            ],
        ],
    ];

    public static function schemaAppearsComplete($db): bool
    {
        try {
            foreach (self::TABLES as $table => $shape) {
                $tableRow = $db->createCommand(
                    'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES'
                        . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
                    [':table' => $table]
                )->queryOne();
                if (!is_array($tableRow) || strtolower((string)$tableRow['ENGINE']) !== 'innodb'
                    || stripos((string)$tableRow['TABLE_COLLATION'], 'utf8mb4_') !== 0
                    || !self::columnsAppearComplete($db, $table, $shape['columns'])
                    || !self::indexesAppearComplete($db, $table, $shape['indexes'])
                    || !self::foreignKeysAppearComplete($db, $table, $shape['foreign_keys'])) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable $error) {
            return false;
        }
    }

    public static function migrationAppearsApplied($db): bool
    {
        return self::schemaAppearsComplete($db);
    }

    public static function assertSchemaAppearsComplete($db): void
    {
        if (!self::schemaAppearsComplete($db)) {
            throw new \RuntimeException('Migration 080 left the library use schema incomplete.');
        }
    }

    public static function assertMigrationSchemaAfterExecution($db, string $filename): void
    {
        if ($filename === self::MIGRATION) {
            self::assertSchemaAppearsComplete($db);
        }
    }

    public static function baselineCurrentSchema($db, array $files, bool $dryRun): array
    {
        $remainingFiles = [];
        $libraryUseFile = null;
        foreach ($files as $file) {
            if ($file['filename'] === self::MIGRATION) {
                $libraryUseFile = $file;
            } else {
                $remainingFiles[] = $file;
            }
        }
        $result = InventoryReportMigrationRecognitionService::baselineCurrentSchema($db, $remainingFiles, $dryRun);
        if ($libraryUseFile === null) {
            return $result;
        }

        if (!self::schemaAppearsComplete($db)) {
            if (!$dryRun) {
                $started = microtime(true);
                MigrationService::executeMigrationFile($db, $libraryUseFile);
                $db->createCommand()->insert('schema_migrations', [
                    'filename' => $libraryUseFile['filename'], 'checksum' => $libraryUseFile['checksum'],
                    'execution_ms' => (int)round((microtime(true) - $started) * 1000),
                ])->execute();
            }
            $result['applied'][] = self::MIGRATION;
        } else {
            if (!$dryRun) {
                $db->createCommand()->insert('schema_migrations', [
                    'filename' => $libraryUseFile['filename'], 'checksum' => $libraryUseFile['checksum'], 'execution_ms' => 0,
                ])->execute();
            }
            $result['baselined'][] = self::MIGRATION;
        }
        return $result;
    }

    private static function columnsAppearComplete($db, string $table, array $expected): bool
    {
        $rows = $db->createCommand(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME FROM information_schema.COLUMNS'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            [':table' => $table]
        )->queryAll();
        $columns = [];
        foreach ($rows as $row) {
            $columns[strtolower((string)$row['COLUMN_NAME'])] = $row;
        }
        foreach ($expected as $name => $shape) {
            if (!isset($columns[$name])) {
                return false;
            }
            $column = $columns[$name];
            $actualDefault = $column['COLUMN_DEFAULT'];
            if ($shape[2] === null && is_string($actualDefault) && strtoupper(trim($actualDefault)) === 'NULL') {
                $actualDefault = null;
            }
            $defaultMatches = $shape[2] === null
                ? $actualDefault === null
                : trim((string)$actualDefault, "'") === (string)$shape[2];
            $characterSetMatches = preg_match('/^(?:char|varchar|tinytext|text|mediumtext|longtext|enum|set)(?:\\(|$)/', $shape[0]) !== 1
                || strtolower((string)$column['CHARACTER_SET_NAME']) === 'utf8mb4';
            if (self::normalizeColumnType((string)$column['COLUMN_TYPE']) !== $shape[0]
                || strtoupper((string)$column['IS_NULLABLE']) !== $shape[1]
                || !$defaultMatches || !$characterSetMatches || strtolower((string)$column['EXTRA']) !== $shape[3]) {
                return false;
            }
        }
        return true;
    }

    private static function normalizeColumnType(string $type): string
    {
        if (preg_match('/^enum\\((.*)\\)$/i', $type, $matches) === 1) {
            return 'enum(' . $matches[1] . ')';
        }
        $type = strtolower($type);
        if (preg_match('/^(tinyint|smallint|mediumint|int|bigint)\((\d+)\)(.*)$/', $type, $matches) === 1
            && !($matches[1] === 'tinyint' && $matches[2] === '1')) {
            return $matches[1] . $matches[3];
        }
        return $type;
    }

    private static function indexesAppearComplete($db, string $table, array $expected): bool
    {
        foreach ($expected as $name => $shape) {
            $rows = $db->createCommand(
                'SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index ORDER BY SEQ_IN_INDEX',
                [':table' => $table, ':index' => $name]
            )->queryAll();
            if (count($rows) !== count($shape[0])) {
                return false;
            }
            foreach ($shape[0] as $position => $column) {
                if ((int)$rows[$position]['NON_UNIQUE'] !== ($shape[1] ? 0 : 1)
                    || (int)$rows[$position]['SEQ_IN_INDEX'] !== $position + 1
                    || strtolower((string)$rows[$position]['COLUMN_NAME']) !== $column
                    || $rows[$position]['SUB_PART'] !== null) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function foreignKeysAppearComplete($db, string $table, array $expected): bool
    {
        $rows = $db->createCommand(
            'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA, k.REFERENCED_TABLE_NAME,'
                . ' k.REFERENCED_COLUMN_NAME, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k'
                . ' INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA'
                . ' AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME'
                . ' WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.TABLE_NAME = :table'
                . ' AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            [':table' => $table]
        )->queryAll();
        $actual = [];
        foreach ($rows as $row) {
            $actual[$row['CONSTRAINT_NAME']][] = [
                strtolower((string)$row['COLUMN_NAME']), strtolower((string)$row['REFERENCED_TABLE_SCHEMA']),
                strtolower((string)$row['REFERENCED_TABLE_NAME']), strtolower((string)$row['REFERENCED_COLUMN_NAME']),
                strtoupper((string)$row['DELETE_RULE']),
            ];
        }
        if (count($actual) !== count($expected)) {
            return false;
        }
        $database = strtolower((string)$db->createCommand('SELECT DATABASE()')->queryScalar());
        foreach ($expected as $name => $shape) {
            if (!isset($actual[$name]) || count($actual[$name]) !== count($shape[0])) {
                return false;
            }
            foreach ($shape[0] as $position => $column) {
                if ($actual[$name][$position] !== [
                    $column, $database, strtolower($shape[1]), strtolower($shape[2][$position]), strtoupper($shape[3]),
                ]) {
                    return false;
                }
            }
        }
        return true;
    }
}
