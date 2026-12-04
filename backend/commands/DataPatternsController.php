<?php

namespace app\commands;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use app\services\DataPatternSamplingService;
use app\services\FolioSchemaService;

/**
 * Samples the live LDLite/MetaDB database to build data_patterns.json.
 *
 * This file documents actual column data types (especially JSON-in-text traps),
 * sample values for enum-like columns, and preferred query approaches for
 * tables that commonly cause AI-generated SQL errors.
 *
 * Usage:
 *   php yii data-patterns/generate           — full discovery
 *   php yii data-patterns/generate --force   — regenerate even if cache is fresh
 *   php yii data-patterns/location-references — refresh runtime location hierarchy cache
 *   php yii data-patterns/show               — print current patterns summary
 */
class DataPatternsController extends Controller
{
    /** @var bool Force regeneration even if cache is fresh. */
    public $force = false;

    /** @var string|int|null Positive sampleLimit; defaults to 25 when omitted. */
    public $sampleLimit;

    /** @inheritdoc */
    public function options($actionID)
    {
        return array_merge(parent::options($actionID), ['force', 'sampleLimit']);
    }

    /**
     * Generate data_patterns.json by sampling the live LDLite database.
     * --sampleLimit accepts positive digits, defaults to 25, and must be below PHP_INT_MAX.
     */
    public function actionGenerate()
    {
        $sampleLimit = DataPatternSamplingService::validateSampleLimit($this->sampleLimit);
        if ($sampleLimit === null) {
            $this->stderr("sampleLimit must be a positive integer whose increment is representable.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $patternsPath = Yii::getAlias('@app/data/data_patterns.json');
        $locationPath = Yii::getAlias('@app/data/location_reference_cache.json');
        if (!$this->force && is_file($patternsPath)) {
            $contents = @file_get_contents($patternsPath);
            $existing = $contents === false ? null : FolioSchemaService::decodeDataPatterns($contents);
            if ($existing !== null && !empty($existing['_discovered_at'])) {
                $age = time() - strtotime($existing['_discovered_at']);
                if ($age < 86400) {
                    $this->stdout("data_patterns.json is fresh (" . round($age / 3600, 1) . "h old). Use --force to regenerate.\n");
                    return ExitCode::OK;
                }
            }
        }

        try {
            $db = Yii::$app->folioDb;
        } catch (\Throwable $error) {
            $this->stderr("Cannot connect to FOLIO DB: " . $error->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $allColumns = FolioSchemaService::discoverAllColumns();
        if (empty($allColumns)) {
            $this->stderr("Column discovery returned no tables; data_patterns.json was left unchanged.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $service = new DataPatternSamplingService($db, $patternsPath, $locationPath);
        try {
            $sampling = $service->sample($allColumns, $sampleLimit);
            foreach ($sampling['diagnostics'] as $diagnostic) {
                $this->stderr($diagnostic . "\n");
            }
            $missingDiagnostics = $service->missingSampleDiagnostics($sampling);
            foreach ($missingDiagnostics as $diagnostic) {
                $this->stderr($diagnostic . "\n");
            }
            $sampling['diagnostics'] = array_merge($sampling['diagnostics'], $missingDiagnostics);
            $locationOutput = $this->buildLocationReferenceCache($db);
            $result = $service->publish($sampling, $locationOutput);
        } catch (\Throwable $error) {
            $this->stderr($error->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("\nDone! Generated patterns for " . $result['tableCount'] . " tables → {$patternsPath}\n");
        $this->stdout("Tables with JSON-in-text warnings: " . $result['jsonTextTableCount'] . "\n");
        $this->stdout("Sampled columns: " . $result['sampledColumns'] . "\n");
        $this->stdout("Location hierarchy references: " . $result['locationReferenceCount'] . "\n");
        return ExitCode::OK;
    }

    /**
     * Refresh only the runtime location/library/campus reference cache.
     */
    public function actionLocationReferences()
    {
        try {
            $db = Yii::$app->folioDb;
            $locationPath = Yii::getAlias('@runtime/cache/location_reference_cache.json');
            $locationOutput = $this->buildLocationReferenceCache($db);
            DataPatternSamplingService::publishJson($locationPath, $locationOutput);
        } catch (\Throwable $error) {
            $this->stderr("Failed to write location_reference_cache.json: " . $error->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Location hierarchy references: " . $locationOutput['_total'] . "\n");
        return ExitCode::OK;
    }

    private function buildLocationReferenceCache($db): array
    {
        $references = [];
        $locationRows = $db->createCommand(
            "SELECT
                'inventory.location__t' AS table_name,
                loc.name,
                loc.code,
                lib.name AS library_name,
                lib.code AS library_code,
                camp.name AS campus_name,
                camp.code AS campus_code
             FROM inventory.location__t loc
             LEFT JOIN inventory.loclibrary__t lib ON loc.library_id = lib.id
             LEFT JOIN inventory.loccampus__t camp ON lib.campus_id = camp.id
             WHERE loc.name IS NOT NULL AND loc.name <> ''
             ORDER BY loc.name"
        )->queryAll();
        $this->appendLocationReferenceRows($references, $locationRows);

        $libraryRows = $db->createCommand(
            "SELECT
                'inventory.loclibrary__t' AS table_name,
                lib.name,
                lib.code,
                NULL AS library_name,
                lib.code AS library_code,
                camp.name AS campus_name,
                camp.code AS campus_code
             FROM inventory.loclibrary__t lib
             LEFT JOIN inventory.loccampus__t camp ON lib.campus_id = camp.id
             WHERE lib.name IS NOT NULL AND lib.name <> ''
             ORDER BY lib.name"
        )->queryAll();
        $this->appendLocationReferenceRows($references, $libraryRows);

        $campusRows = $db->createCommand(
            "SELECT
                'inventory.loccampus__t' AS table_name,
                camp.name,
                camp.code,
                NULL AS library_name,
                NULL AS library_code,
                camp.name AS campus_name,
                camp.code AS campus_code
             FROM inventory.loccampus__t camp
             WHERE camp.name IS NOT NULL AND camp.name <> ''
             ORDER BY camp.name"
        )->queryAll();
        $this->appendLocationReferenceRows($references, $campusRows);

        return [
            '_note' => 'Local cache of FOLIO location hierarchy names used to disambiguate NL2SQL prompts. Generated by php yii data-patterns/generate.',
            '_discovered_at' => date('c'),
            '_total' => count($references),
            'references' => $references,
        ];
    }

    private function appendLocationReferenceRows(array &$references, array $rows): void
    {
        foreach ($rows as $row) {
            $tableName = trim((string)($row['table_name'] ?? ''));
            $name = trim((string)($row['name'] ?? ''));
            if ($tableName === '' || $name === '') {
                continue;
            }

            $reference = [
                'table' => $tableName,
                'name' => $name,
            ];

            foreach (['code', 'library_name', 'library_code', 'campus_name', 'campus_code'] as $field) {
                $value = trim((string)($row[$field] ?? ''));
                if ($value !== '') {
                    $reference[$field] = $value;
                }
            }

            $references[] = $reference;
        }
    }

    /**
     * Print a human-readable summary of the current data_patterns.json.
     */
    public function actionShow()
    {
        $outPath = Yii::getAlias('@app/data/data_patterns.json');
        if (!file_exists($outPath)) {
            $this->stderr("data_patterns.json not found. Run: php yii data-patterns/generate\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $contents = @file_get_contents($outPath);
        $data = $contents === false ? null : FolioSchemaService::decodeDataPatterns($contents);
        if ($data === null) {
            $this->stderr("Failed to parse data_patterns.json\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("data_patterns.json — Generated: " . ($data['_discovered_at'] ?? 'unknown') . "\n");
        $this->stdout("Tables with patterns: " . count($data['tables'] ?? []) . "\n\n");

        foreach ($data['tables'] ?? [] as $tableName => $info) {
            $this->stdout("  {$tableName}\n");
            foreach ($info['columnWarnings'] ?? [] as $col => $warn) {
                $this->stdout("    ⚠️  {$col}: {$warn}\n");
            }
            foreach ($info['sampleValues'] ?? [] as $col => $vals) {
                $preview = implode(', ', array_slice($vals, 0, 5));
                $more = count($vals) > 5 ? ' (+' . (count($vals) - 5) . ' more)' : '';
                $status = 'unknown';
                if (($info['sampleComplete'][$col] ?? null) === true) {
                    $status = 'complete';
                } elseif (($info['sampleComplete'][$col] ?? null) === false) {
                    $status = 'truncated';
                }
                $this->stdout("    📋 {$col} ({$status}): [{$preview}{$more}]\n");
            }
            foreach ($info['preferredApproach'] ?? [] as $line) {
                $this->stdout("    ✅ {$line}\n");
            }
            $this->stdout("\n");
        }

        return ExitCode::OK;
    }

}
