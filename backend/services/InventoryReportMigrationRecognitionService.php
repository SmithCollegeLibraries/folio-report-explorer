<?php

namespace app\services;

final class InventoryReportMigrationRecognitionService
{
    private const MIGRATIONS = [
        '077_collection_size_report.sql' => ['collection-size'],
        '078_item_status_reports.sql' => ['item-status-by-library', 'missing-and-lost-items'],
        '079_location_reports.sql' => ['shelf-list-by-location', 'items-in-temporary-location', 'location-directory'],
    ];

    public static function migrationAppearsApplied($db, string $filename): bool
    {
        if (!isset(self::MIGRATIONS[$filename])) {
            return false;
        }

        foreach (self::MIGRATIONS[$filename] as $slug) {
            $exists = $db->createCommand(
                'SELECT slug FROM report_templates WHERE slug = :slug LIMIT 1',
                [':slug' => $slug]
            )->queryScalar();
            if ($exists === false || $exists === null) {
                return false;
            }
        }

        return true;
    }

    public static function baselineCurrentSchema($db, array $files, bool $dryRun): array
    {
        $baselineFiles = [];
        $inventoryFiles = [];
        foreach ($files as $file) {
            if (isset(self::MIGRATIONS[$file['filename']])) {
                $inventoryFiles[] = $file;
            } else {
                $baselineFiles[] = $file;
            }
        }

        $result = ItemCountCampusMigrationRecognitionService::baselineCurrentSchema($db, $baselineFiles, $dryRun);
        foreach ($inventoryFiles as $file) {
            if (self::migrationAppearsApplied($db, $file['filename'])) {
                if (!$dryRun) {
                    $db->createCommand()->insert('schema_migrations', [
                        'filename' => $file['filename'], 'checksum' => $file['checksum'], 'execution_ms' => 0,
                    ])->execute();
                }
                $result['baselined'][] = $file['filename'];
                continue;
            }

            if (!$dryRun) {
                $started = microtime(true);
                MigrationService::executeMigrationFile($db, $file);
                $db->createCommand()->insert('schema_migrations', [
                    'filename' => $file['filename'], 'checksum' => $file['checksum'],
                    'execution_ms' => (int)round((microtime(true) - $started) * 1000),
                ])->execute();
            }
            $result['applied'][] = $file['filename'];
        }

        return $result;
    }
}
