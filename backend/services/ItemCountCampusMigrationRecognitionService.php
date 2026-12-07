<?php

namespace app\services;

final class ItemCountCampusMigrationRecognitionService
{
    private const MIGRATION = '076_item_count_campus_table.sql';
    private const REPORT_SLUG = 'item-count-by-material-and-campus';

    public static function migrationAppearsApplied($db): bool
    {
        return empty(self::staleFields($db));
    }

    public static function warnIfUnapplied($db): bool
    {
        $fields = self::staleFields($db);
        if (empty($fields)) {
            return true;
        }
        error_log(
            'WARNING: Report slug ' . self::REPORT_SLUG . ' still references loc-campus__t in '
                . implode(', ', $fields) . '; owner repair needed.'
        );
        return false;
    }

    private static function staleFields($db): array
    {
        $report = $db->createCommand(
            'SELECT sql_template, parameters FROM report_templates WHERE slug = :slug',
            [':slug' => self::REPORT_SLUG]
        )->queryOne();
        if (!is_array($report)) {
            return [];
        }
        $fields = [];
        if (strpos((string)($report['sql_template'] ?? ''), 'loc-campus__t') !== false) {
            $fields[] = 'sql_template';
        }

        $parameters = json_decode((string)($report['parameters'] ?? ''), true);
        if (!is_array($parameters)) {
            $fields[] = 'parameters';
            return $fields;
        }
        foreach ($parameters as $parameter) {
            if (is_array($parameter) && ($parameter['name'] ?? '') === 'campusName'
                && strpos((string)($parameter['options_sql'] ?? ''), 'loc-campus__t') !== false) {
                $fields[] = 'campusName.options_sql';
                break;
            }
        }
        return $fields;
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
                if (!self::warnIfUnapplied($db)) {
                    return $result;
                }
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
