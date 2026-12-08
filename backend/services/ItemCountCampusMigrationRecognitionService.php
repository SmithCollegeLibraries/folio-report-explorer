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

    public static function warningIfUnapplied($db): ?string
    {
        $fields = self::staleFields($db);
        if (empty($fields)) {
            return null;
        }
        $parametersInvalid = in_array('parameters', $fields, true);
        $staleFields = array_diff($fields, ['parameters']);
        $message = 'WARNING: Report slug ' . self::REPORT_SLUG;
        if (!empty($staleFields)) {
            $message .= ' still references loc-campus__t in ' . implode(', ', $staleFields);
        }
        if ($parametersInvalid) {
            $message .= empty($staleFields)
                ? ' has a parameters field that is not a JSON array, so campusName.options_sql could not be checked'
                : '; parameters field is not a JSON array, so campusName.options_sql could not be checked';
        }
        return $message . '; owner repair needed.';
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
        if (is_string($report['sql_template'] ?? null)
            && strpos($report['sql_template'], 'loc-campus__t') !== false) {
            $fields[] = 'sql_template';
        }

        $parameters = json_decode(is_string($report['parameters'] ?? null) ? $report['parameters'] : '');
        if (!is_array($parameters)) {
            $fields[] = 'parameters';
            return $fields;
        }
        foreach ($parameters as $parameter) {
            $name = is_object($parameter) ? ($parameter->name ?? null) : null;
            $campusName = self::nameContainsCampusName($name);
            $optionsSql = is_object($parameter) ? ($parameter->options_sql ?? null) : null;
            if ($campusName && is_string($optionsSql) && strpos($optionsSql, 'loc-campus__t') !== false) {
                $fields[] = 'campusName.options_sql';
                break;
            }
        }
        return $fields;
    }

    private static function nameContainsCampusName($value): bool
    {
        if ($value === 'campusName') {
            return true;
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $nestedValue) {
            if (self::nameContainsCampusName($nestedValue)) {
                return true;
            }
        }
        return false;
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
                $warning = self::warningIfUnapplied($db);
                if ($warning !== null) {
                    $result['warnings'][] = $warning;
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
