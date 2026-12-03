<?php

namespace app\services;

class DataPatternSamplingService
{
    private $db;
    private $patternsPath;
    private $writeTempFile;

    public function __construct($db, string $patternsPath, ?callable $writeTempFile = null)
    {
        $this->db = $db;
        $this->patternsPath = $patternsPath;
        $this->writeTempFile = $writeTempFile;
    }

    public function generate(
        array $allColumns,
        int $sampleLimit,
        array $priorityTables,
        array $enumColumnNames,
        array $preferredApproaches,
        array $additionalSampleColumns
    ): array {
        if ($sampleLimit < 1) {
            throw new \InvalidArgumentException('sampleLimit must be at least 1.');
        }
        if (empty($allColumns)) {
            throw new \RuntimeException('Column discovery returned no tables; data_patterns.json was left unchanged.');
        }

        $patterns = $this->loadExistingPatterns();
        $previousPatterns = $patterns;
        foreach ($patterns as &$info) {
            if (is_array($info)) {
                unset($info['sampleComplete']);
            }
        }
        unset($info);

        $jsonTextTables = $this->findJsonTextColumns($allColumns);
        $diagnostics = [];
        $sampledColumns = 0;
        $priorityTableSet = array_fill_keys($priorityTables, true);

        foreach ($priorityTables as $tableName) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }

            $oldInfo = isset($previousPatterns[$tableName]) && is_array($previousPatterns[$tableName])
                ? $previousPatterns[$tableName]
                : [];
            $expectedNames = $this->previousSampleNames(
                $oldInfo,
                $enumColumnNames,
                isset($additionalSampleColumns[$tableName]) ? $additionalSampleColumns[$tableName] : []
            );

            if (!isset($allColumns[$tableName]) || !is_array($allColumns[$tableName])) {
                foreach (array_unique(array_merge(
                    $expectedNames,
                    isset($additionalSampleColumns[$tableName]) ? $additionalSampleColumns[$tableName] : []
                )) as $columnName) {
                    $diagnostics[] = $tableName . '.' . $columnName . ': table missing from column discovery';
                }
                continue;
            }

            $columnsByName = [];
            $warnings = [];
            foreach ($jsonTextTables[$tableName] ?? [] as $columnName => $_) {
                $warnings[$columnName] = 'TEXT column containing a JSON string. Must cast to ::jsonb before using -> or ->> operators. PREFER alternative tables/approaches listed below over parsing this column.';
            }

            foreach ($allColumns[$tableName] as $column) {
                if (!is_array($column) || !isset($column['name'], $column['type'])) {
                    continue;
                }
                $name = $column['name'];
                $type = $column['type'];
                $columnsByName[$name] = $column;

                if ($type === 'numeric' && (strpos($name, '_date') !== false || strpos($name, 'date_') !== false)) {
                    $warnings[$name] = "NUMERIC type — epoch milliseconds, not a standard timestamp. Do not use DATE() or INTERVAL arithmetic directly; convert with: to_timestamp({$name}::bigint / 1000)";
                }
                if ($type === 'text' && substr($name, -3) === '_id' && $name !== '__id'
                    && in_array($name, ['parsed_record__id', 'external_ids_holder__instance_id', 'external_ids_holder__instance_hrid'], true)) {
                    $warnings[$name] = 'TEXT type (UUID stored as text string, NOT a uuid type — do not cast or use uuid operators, join directly with =)';
                }

                $isExtraColumn = in_array($name, isset($additionalSampleColumns[$tableName]) ? $additionalSampleColumns[$tableName] : [], true);
                $isCommonColumn = in_array($name, $enumColumnNames, true)
                    || (in_array($tableName, $priorityTables, true) && in_array($name, ['name', 'code', 'group'], true));
                if (($isExtraColumn || $isCommonColumn) && in_array($type, ['text', 'varchar'], true)) {
                    $this->sampleColumn($tableName, $name, $sampleLimit, $patterns, $diagnostics);
                    $sampledColumns++;
                }
            }

            foreach (array_unique(array_merge(
                isset($additionalSampleColumns[$tableName]) ? $additionalSampleColumns[$tableName] : [],
                $expectedNames
            )) as $columnName) {
                if (!isset($columnsByName[$columnName])) {
                    $diagnostics[] = $tableName . '.' . $columnName . ': column missing from discovery';
                }
            }

            $this->mergeWarnings($patterns, $tableName, $warnings);
        }

        foreach ($jsonTextTables as $tableName => $columns) {
            if (isset($priorityTableSet[$tableName]) || FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }
            $warnings = [];
            foreach ($columns as $columnName => $_) {
                $warnings[$columnName] = 'TEXT column containing a JSON string. Cast to ::jsonb before JSON operators.';
            }
            $this->mergeWarnings($patterns, $tableName, $warnings);
        }

        foreach ($preferredApproaches as $tableName => $approaches) {
            if (!isset($patterns[$tableName]) || !is_array($patterns[$tableName])) {
                $patterns[$tableName] = [];
            }
            $existing = isset($patterns[$tableName]['preferredApproach']) && is_array($patterns[$tableName]['preferredApproach'])
                ? $patterns[$tableName]['preferredApproach']
                : [];
            $patterns[$tableName]['preferredApproach'] = array_values(array_unique(array_merge($existing, $approaches)));
        }

        foreach ($patterns as $tableName => &$info) {
            if (!is_array($info)) {
                $info = [];
            }
            if (empty($info['sampleComplete']) || !is_array($info['sampleComplete'])) {
                unset($info['sampleComplete']);
            }
        }
        unset($info);
        $output = [
            '_note' => 'Auto-generated column type warnings and sample values for AI prompt context. Edit preferredApproach entries manually.',
            '_discovered_at' => date('c'),
            '_tables_with_patterns' => count($patterns),
            'tables' => $patterns,
        ];
        $this->publish($output);

        return [
            'diagnostics' => $diagnostics,
            'tableCount' => count($patterns),
            'jsonTextTableCount' => count($jsonTextTables),
            'sampledColumns' => $sampledColumns,
        ];
    }
    private function findJsonTextColumns(array $allColumns): array
    {
        $found = [];
        $skipNames = ['id', 'name', 'code', 'barcode', 'title', 'description', 'note', 'hrid', '__id', 'created_by_user_id', 'updated_by_user_id'];
        foreach ($allColumns as $tableName => $columns) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!is_array($column) || !isset($column['name'], $column['type'])
                    || !in_array($column['type'], ['text', 'varchar'], true)
                    || in_array($column['name'], $skipNames, true)) {
                    continue;
                }
                $name = $column['name'];
                try {
                    $row = $this->db->createCommand(
                        "SELECT \"{$name}\" FROM {$tableName} WHERE \"{$name}\" IS NOT NULL AND \"{$name}\" != '' LIMIT 1"
                    )->queryOne(\PDO::FETCH_NUM);
                } catch (\Throwable $error) {
                    continue;
                }
                if ($row === false || $row === null || !isset($row[0])) {
                    continue;
                }
                $value = ltrim((string) $row[0]);
                if (strncmp($value, '{', 1) !== 0 && strncmp($value, '[', 1) !== 0) {
                    continue;
                }
                json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $found[$tableName][$name] = true;
                }
            }
        }
        return $found;
    }
    private function previousSampleNames(array $info, array $enumColumnNames, array $additionalNames): array
    {
        $names = array_merge(
            isset($info['sampleComplete']) && is_array($info['sampleComplete']) ? array_keys($info['sampleComplete']) : [],
            isset($info['sampleValues']) && is_array($info['sampleValues']) ? array_keys($info['sampleValues']) : []
        );
        return array_values(array_unique(array_filter($names, function ($name) use ($enumColumnNames, $additionalNames) {
            return in_array($name, $enumColumnNames, true)
                || in_array($name, ['name', 'code', 'group'], true)
                || in_array($name, $additionalNames, true);
        })));
    }
    private function sampleColumn(string $tableName, string $columnName, int $sampleLimit, array &$patterns, array &$diagnostics): void
    {
        try {
            $values = $this->db->createCommand(
                "SELECT DISTINCT \"{$columnName}\" FROM {$tableName} WHERE \"{$columnName}\" IS NOT NULL ORDER BY \"{$columnName}\" LIMIT :lim",
                [':lim' => $sampleLimit + 1]
            )->queryColumn();
        } catch (\Throwable $error) {
            unset($patterns[$tableName]['sampleComplete'][$columnName]);
            $diagnostics[] = $tableName . '.' . $columnName . ': ' . $error->getMessage();
            return;
        }

        $values = array_values((array) $values);
        if (empty($values)) {
            unset($patterns[$tableName]['sampleValues'][$columnName]);
            unset($patterns[$tableName]['sampleComplete'][$columnName]);
            return;
        }

        $patterns[$tableName]['sampleValues'][$columnName] = array_slice($values, 0, $sampleLimit);
        $patterns[$tableName]['sampleComplete'][$columnName] = count($values) <= $sampleLimit;
    }

    private function mergeWarnings(array &$patterns, string $tableName, array $warnings): void
    {
        if (empty($warnings)) {
            return;
        }
        if (!isset($patterns[$tableName]) || !is_array($patterns[$tableName])) {
            $patterns[$tableName] = [];
        }
        $existing = isset($patterns[$tableName]['columnWarnings']) && is_array($patterns[$tableName]['columnWarnings'])
            ? $patterns[$tableName]['columnWarnings']
            : [];
        $patterns[$tableName]['columnWarnings'] = array_merge($existing, $warnings);
    }

    private function loadExistingPatterns(): array
    {
        if (!is_file($this->patternsPath) || !is_readable($this->patternsPath)) {
            return [];
        }
        $contents = @file_get_contents($this->patternsPath);
        $data = $contents === false ? null : json_decode($contents, true);
        return is_array($data) && isset($data['tables']) && is_array($data['tables']) ? $data['tables'] : [];
    }
    private function publish(array $output): void
    {
        $json = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode data_patterns.json: ' . json_last_error_msg());
        }

        $directory = dirname($this->patternsPath);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create artifact directory: ' . $directory);
        }
        $permissions = is_file($this->patternsPath) ? @fileperms($this->patternsPath) : false;
        if (is_file($this->patternsPath) && $permissions === false) {
            throw new \RuntimeException('Could not read artifact permissions.');
        }
        $mode = $permissions === false ? 0644 : ($permissions & 0777);
        $temporaryPath = @tempnam($directory, basename($this->patternsPath) . '.tmp.');
        if ($temporaryPath === false) {
            throw new \RuntimeException('Could not create a temporary artifact in ' . $directory);
        }
        if (realpath(dirname($temporaryPath)) !== realpath($directory)) {
            @unlink($temporaryPath);
            throw new \RuntimeException('Temporary artifact was not created in the destination directory.');
        }

        try {
            $written = $this->writeTempFile === null
                ? @file_put_contents($temporaryPath, $json)
                : call_user_func($this->writeTempFile, $temporaryPath, $json);
            if ($written !== strlen($json)) {
                throw new \RuntimeException('Could not write the complete data_patterns.json artifact.');
            }
            if (!@chmod($temporaryPath, $mode)) {
                throw new \RuntimeException('Could not set artifact permissions.');
            }
            if (!@rename($temporaryPath, $this->patternsPath)) {
                throw new \RuntimeException('Could not replace data_patterns.json atomically.');
            }
            $temporaryPath = null;
        } finally {
            if ($temporaryPath !== null && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }
}
