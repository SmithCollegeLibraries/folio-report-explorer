<?php

namespace app\services;

class DataPatternSamplingService
{
    const PRIORITY_TABLES = [
        'folio_source_record.records__t', 'circulation.loan__t', 'circulation.audit_loan__t',
        'circulation.request__t', 'circulation.check_in__t', 'invoice.invoices__t',
        'invoice.invoice_lines__t', 'finance.transaction__t', 'finance.budget__t',
        'finance.fund__t', 'finance.fiscal_year__t', 'orders.po_line__t',
        'orders.purchase_order__t', 'inventory.item__t', 'inventory.holdings_record__t',
        'inventory.instance__t', 'inventory.material_type__t', 'inventory.instance_type__t',
        'inventory.instance_status__t', 'inventory.instance_format__t', 'inventory.loan_type__t',
        'inventory.holdings_type__t', 'inventory.call_number_type__t', 'inventory.location__t',
        'inventory.loclibrary__t', 'inventory.loccampus__t', 'inventory.locinstitution__t',
        'users.groups__t', 'finance.expense_class__t', 'finance.fund_type__t',
        'finance.ledger__t', 'orders.acquisitions_unit__t', 'organizations.organizations__t',
        'feesfines.feefines__t', 'feesfines.owners__t',
    ];

    const ENUM_COLUMN_NAMES = [
        'action', 'loan__action', 'status', 'workflow_status', 'payment_status',
        'invoice_line_status', 'record_type', 'request_type', 'item_status',
        'transaction_type', 'transaction_action', 'code', 'name', 'group',
    ];

    const ADDITIONAL_SAMPLE_COLUMNS = [
        'orders.po_line__t' => ['order_format', 'receipt_status'],
        'orders.purchase_order__t' => ['order_type', 'close_reason__reason'],
    ];

    private $db, $patternsPath, $locationPath, $writeTempFile;

    public function __construct($db, string $patternsPath, string $locationPath, ?callable $writeTempFile = null)
    {
        $this->db = $db;
        $this->patternsPath = $patternsPath;
        $this->locationPath = $locationPath;
        $this->writeTempFile = $writeTempFile;
    }

    protected function priorityTables(): array
    {
        return self::PRIORITY_TABLES;
    }

    public function sample(array $allColumns, int $sampleLimit): array
    {
        if ($sampleLimit < 1 || $sampleLimit > 1000) {
            throw new \InvalidArgumentException('sampleLimit must be between 1 and 1000.');
        }
        if (empty($allColumns)) {
            throw new \RuntimeException('Column discovery returned no tables; data_patterns.json was left unchanged.');
        }

        $diagnostics = [];
        $jsonTextTables = $this->findJsonTextColumns($allColumns, $diagnostics);
        $eligibleNames = [];
        $discoveredNames = [];
        $sampleResults = [];
        $warnings = [];
        $priorityTables = $this->priorityTables();
        $prioritySet = array_fill_keys($priorityTables, true);

        foreach ($allColumns as $tableName => $columns) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }
            if (isset($prioritySet[$tableName])) {
                $warnings[$tableName] = $this->columnWarnings($tableName, $columns, $jsonTextTables[$tableName] ?? []);
            } elseif (isset($jsonTextTables[$tableName])) {
                foreach ($jsonTextTables[$tableName] as $name => $_) {
                    $warnings[$tableName][$name] = 'TEXT column containing a JSON string. Cast to ::jsonb before JSON operators.';
                }
            }
        }

        foreach ($priorityTables as $tableName) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }
            $eligible = $this->eligibleNames($tableName);
            $eligibleNames[$tableName] = $eligible;
            $columns = isset($allColumns[$tableName]) && is_array($allColumns[$tableName]) ? $allColumns[$tableName] : [];
            $tableSql = null;
            if (!empty($columns)) {
                try {
                    $tableSql = $this->quoteTable($tableName);
                } catch (\Throwable $error) {
                    foreach ($columns as $column) {
                        if (isset($column['name'])) {
                            $diagnostics[] = $tableName . '.' . $column['name'] . ': ' . $error->getMessage();
                        }
                    }
                    continue;
                }
            }

            foreach ($columns as $column) {
                if (!is_array($column) || !isset($column['name'], $column['type'])) {
                    continue;
                }
                $name = (string)$column['name'];
                $discoveredNames[$tableName][$name] = true;
                if (!isset($eligible[$name]) || !in_array($column['type'], ['text', 'varchar'], true)) {
                    continue;
                }
                try {
                    $rows = $this->db->createCommand(
                        'SELECT DISTINCT ' . $this->quoteIdentifier($name) . ' FROM ' . $tableSql
                        . ' WHERE ' . $this->quoteIdentifier($name) . ' IS NOT NULL ORDER BY '
                        . $this->quoteIdentifier($name) . ' LIMIT :lim',
                        [':lim' => $sampleLimit + 1]
                    )->queryColumn();
                    $rows = array_values((array)$rows);
                    $sampleResults[$tableName][$name] = [
                        'values' => array_slice($rows, 0, $sampleLimit),
                        'complete' => empty($rows) ? null : count($rows) <= $sampleLimit,
                    ];
                } catch (\Throwable $error) {
                    $diagnostics[] = $tableName . '.' . $name . ': ' . $error->getMessage();
                }
            }
        }

        return [
            'diagnostics' => $diagnostics,
            'eligibleNames' => $eligibleNames,
            'discoveredNames' => $discoveredNames,
            'jsonTextTables' => $jsonTextTables,
            'sampleResults' => $sampleResults,
            'warnings' => $warnings,
        ];
    }

    public function publish(array $sampling, array $locationOutput): array
    {
        $merged = $this->mergePatterns($sampling);
        $patterns = $merged['patterns'];
        $sampledColumns = 0;
        foreach ($sampling['sampleResults'] as $columns) {
            $sampledColumns += count($columns);
        }
        $patternOutput = [
            '_note' => 'Auto-generated column type warnings and sample values for AI prompt context. Edit preferredApproach entries manually.',
            '_discovered_at' => date('c'),
            '_tables_with_patterns' => count($patterns),
            'tables' => $patterns,
        ];
        $locationJson = $this->encode($locationOutput, 'location_reference_cache.json');
        $patternsJson = $this->encode($patternOutput, 'data_patterns.json');

        $this->writeAtomically($this->locationPath, $locationJson);
        $this->writeAtomically($this->patternsPath, $patternsJson);

        return [
            'diagnostics' => $merged['diagnostics'],
            'tableCount' => count($patterns),
            'jsonTextTableCount' => count($sampling['jsonTextTables']),
            'sampledColumns' => $sampledColumns,
            'locationReferenceCount' => count($locationOutput['references'] ?? []),
        ];
    }

    public function publishJson(string $path, array $output): void
    {
        $this->writeAtomically($path, $this->encode($output, basename($path)));
    }
    private function findJsonTextColumns(array $allColumns, array &$diagnostics): array
    {
        $found = [];
        $skipNames = ['id', 'name', 'code', 'barcode', 'title', 'description', 'note', 'hrid', '__id', 'created_by_user_id', 'updated_by_user_id'];
        foreach ($allColumns as $tableName => $columns) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) {
                continue;
            }
            try {
                $tableSql = $this->quoteTable($tableName);
            } catch (\Throwable $error) {
                foreach ($columns as $column) {
                    if (isset($column['name'])) {
                        $diagnostics[] = $tableName . '.' . $column['name'] . ': ' . $error->getMessage();
                    }
                }
                continue;
            }
            foreach ($columns as $column) {
                if (!is_array($column) || !isset($column['name'], $column['type'])
                    || !in_array($column['type'], ['text', 'varchar'], true)
                    || in_array($column['name'], $skipNames, true)) {
                    continue;
                }
                $name = (string)$column['name'];
                try {
                    $row = $this->db->createCommand(
                        'SELECT ' . $this->quoteIdentifier($name) . ' FROM ' . $tableSql
                        . ' WHERE ' . $this->quoteIdentifier($name) . " IS NOT NULL AND "
                        . $this->quoteIdentifier($name) . " != '' LIMIT 1"
                    )->queryOne(\PDO::FETCH_NUM);
                } catch (\Throwable $error) {
                    $diagnostics[] = $tableName . '.' . $name . ': JSON-in-text probe failed: ' . $error->getMessage();
                    continue;
                }
                if ($row === false || $row === null || !isset($row[0])) {
                    continue;
                }
                $value = ltrim((string)$row[0]);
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

    private function columnWarnings(string $tableName, array $columns, array $jsonColumns): array
    {
        $warnings = [];
        foreach ($jsonColumns as $name => $_) {
            $warnings[$name] = 'TEXT column containing a JSON string. Must cast to ::jsonb before using -> or ->> operators. PREFER alternative tables/approaches listed below over parsing this column.';
        }
        foreach ($columns as $column) {
            if (!isset($column['name'], $column['type'])) {
                continue;
            }
            $name = (string)$column['name'];
            if ($column['type'] === 'numeric' && (strpos($name, '_date') !== false || strpos($name, 'date_') !== false)) {
                $warnings[$name] = "NUMERIC type — epoch milliseconds, not a standard timestamp. Do not use DATE() or INTERVAL arithmetic directly; convert with: to_timestamp({$name}::bigint / 1000)";
            }
            if ($column['type'] === 'text' && substr($name, -3) === '_id' && $name !== '__id'
                && in_array($name, ['parsed_record__id', 'external_ids_holder__instance_id', 'external_ids_holder__instance_hrid'], true)) {
                $warnings[$name] = 'TEXT type (UUID stored as text string, NOT a uuid type — do not cast or use uuid operators, join directly with =)';
            }
        }
        return $warnings;
    }

    private function eligibleNames(string $tableName): array
    {
        $names = array_fill_keys(self::ENUM_COLUMN_NAMES, true);
        foreach (self::ADDITIONAL_SAMPLE_COLUMNS[$tableName] ?? [] as $name) {
            $names[$name] = true;
        }
        return $names;
    }

    private function mergePatterns(array $sampling): array
    {
        $patterns = $this->loadExistingPatterns();
        foreach ($patterns as $tableName => &$info) {
            if (!is_array($info)) {
                throw new \RuntimeException('Invalid pattern entry for ' . $tableName . '; data_patterns.json was left unchanged.');
            }
            $eligible = $sampling['eligibleNames'][$tableName] ?? [];
            foreach ($info['sampleComplete'] ?? [] as $columnName => $_) {
                if (isset($eligible[$columnName])) {
                    unset($info['sampleComplete'][$columnName]);
                }
            }
        }
        unset($info);

        $diagnostics = $sampling['diagnostics'];
        foreach ($sampling['eligibleNames'] as $tableName => $eligible) {
            $info = $patterns[$tableName] ?? [];
            $previousNames = array_merge(
                isset($info['sampleValues']) && is_array($info['sampleValues']) ? array_keys($info['sampleValues']) : [],
                isset($info['sampleComplete']) && is_array($info['sampleComplete']) ? array_keys($info['sampleComplete']) : [],
                self::ADDITIONAL_SAMPLE_COLUMNS[$tableName] ?? []
            );
            foreach (array_unique($previousNames) as $columnName) {
                if (isset($eligible[$columnName]) && !isset($sampling['discoveredNames'][$tableName][$columnName])) {
                    $diagnostics[] = $tableName . '.' . $columnName . ': column missing from discovery';
                }
            }
        }

        foreach ($sampling['sampleResults'] as $tableName => $columns) {
            if (!isset($patterns[$tableName]) || !is_array($patterns[$tableName])) {
                $patterns[$tableName] = [];
            }
            foreach ($columns as $columnName => $result) {
                if (empty($result['values'])) {
                    unset($patterns[$tableName]['sampleValues'][$columnName]);
                    unset($patterns[$tableName]['sampleComplete'][$columnName]);
                    continue;
                }
                $patterns[$tableName]['sampleValues'][$columnName] = $result['values'];
                $patterns[$tableName]['sampleComplete'][$columnName] = $result['complete'];
            }
        }

        foreach ($sampling['warnings'] as $tableName => $warnings) {
            if (!isset($patterns[$tableName]) || !is_array($patterns[$tableName])) {
                $patterns[$tableName] = [];
            }
            $existing = isset($patterns[$tableName]['columnWarnings']) && is_array($patterns[$tableName]['columnWarnings'])
                ? $patterns[$tableName]['columnWarnings']
                : [];
            $patterns[$tableName]['columnWarnings'] = array_merge($warnings, $existing);
        }
        foreach ($patterns as &$info) {
            if (empty($info['sampleComplete'])) {
                unset($info['sampleComplete']);
            }
        }
        unset($info);

        return ['patterns' => $patterns, 'diagnostics' => $diagnostics];
    }

    private function loadExistingPatterns(): array
    {
        if (!file_exists($this->patternsPath)) {
            return [];
        }
        if (!is_file($this->patternsPath) || !is_readable($this->patternsPath)) {
            throw new \RuntimeException('Existing data_patterns.json cannot be read; it was left unchanged.');
        }
        $contents = @file_get_contents($this->patternsPath);
        $data = $contents === false ? null : json_decode($contents, true);
        if (!is_array($data) || !isset($data['tables']) || !is_array($data['tables'])) {
            throw new \RuntimeException('Existing data_patterns.json cannot be decoded for merging; it was left unchanged.');
        }
        return $data['tables'];
    }

    private function encode(array $output, string $name): string
    {
        $json = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('Could not encode ' . $name . ': ' . json_last_error_msg());
        }
        return $json;
    }

    private function writeAtomically(string $path, string $json): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Could not create artifact directory: ' . $directory);
        }
        $exists = file_exists($path);
        if ($exists && !is_file($path)) {
            throw new \RuntimeException('Artifact destination is not a regular file: ' . $path);
        }
        $permissions = $exists ? @fileperms($path) : false;
        if ($exists && $permissions === false) {
            throw new \RuntimeException('Could not read artifact permissions: ' . $path);
        }
        $mode = $permissions === false ? 0644 : ($permissions & 07777);
        $temporaryPath = @tempnam($directory, basename($path) . '.tmp.');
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
                throw new \RuntimeException('Could not write the complete artifact.');
            }
            if (!@chmod($temporaryPath, $mode)) {
                throw new \RuntimeException('Could not set artifact permissions.');
            }
            if (!@rename($temporaryPath, $path)) {
                throw new \RuntimeException('Could not replace artifact atomically: ' . $path);
            }
            $temporaryPath = null;
        } finally {
            if ($temporaryPath !== null && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    private function quoteTable(string $tableName): string
    {
        $parts = explode('.', $tableName);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException('Expected a schema-qualified table name.');
        }
        return $this->quoteIdentifier($parts[0]) . '.' . $this->quoteIdentifier($parts[1]);
    }

    private function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
