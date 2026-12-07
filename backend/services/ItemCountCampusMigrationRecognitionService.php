<?php

namespace app\services;

final class ItemCountCampusMigrationRecognitionService
{
    private const MIGRATION = '076_item_count_campus_table.sql';
    private const REPORT_SLUG = 'item-count-by-material-and-campus';

    public static function migrationAppearsApplied($db): bool
    {
        $report = $db->createCommand(
            'SELECT sql_template, parameters FROM report_templates WHERE slug = :slug',
            [':slug' => self::REPORT_SLUG]
        )->queryOne();
        if (!is_array($report)) {
            return true;
        }
        if (strpos((string)($report['sql_template'] ?? ''), 'loc-campus__t') !== false) {
            return false;
        }

        $parameters = json_decode((string)($report['parameters'] ?? ''), true);
        if (!is_array($parameters)) {
            return false;
        }
        foreach ($parameters as $parameter) {
            if (is_array($parameter) && ($parameter['name'] ?? '') === 'campusName'
                && strpos((string)($parameter['options_sql'] ?? ''), 'loc-campus__t') !== false) {
                return false;
            }
        }
        return true;
    }

    public static function baselineCurrentSchema($db, array $files, bool $dryRun): array
    {
        $baselineFiles = [];
        $campusFile = null;
        foreach ($files as $file) {
            if ($file['filename'] === self::MIGRATION) {
                $campusFile = $file;
            } else {
                $baselineFiles[] = $file;
            }
        }

        $result = WeedingMigrationRecognitionService::baselineCurrentSchema($db, $baselineFiles, $dryRun);
        if ($campusFile === null) {
            return $result;
        }

        if (!self::migrationAppearsApplied($db)) {
            if (!$dryRun) {
                $started = microtime(true);
                MigrationService::executeMigrationFile($db, $campusFile);
                $db->createCommand()->insert('schema_migrations', [
                    'filename' => $campusFile['filename'], 'checksum' => $campusFile['checksum'],
                    'execution_ms' => (int)round((microtime(true) - $started) * 1000),
                ])->execute();
            }
            $result['applied'][] = self::MIGRATION;
        } else {
            if (!$dryRun) {
                $db->createCommand()->insert('schema_migrations', [
                    'filename' => $campusFile['filename'], 'checksum' => $campusFile['checksum'], 'execution_ms' => 0,
                ])->execute();
            }
            $result['baselined'][] = self::MIGRATION;
        }
        return $result;
    }
}
