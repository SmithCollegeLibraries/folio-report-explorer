<?php

namespace app\services;

class DataPatternSamplingService
{
    const PRIORITY_TABLES = ['folio_source_record.records__t', 'circulation.loan__t', 'circulation.audit_loan__t', 'circulation.request__t', 'circulation.check_in__t', 'invoice.invoices__t', 'invoice.invoice_lines__t', 'finance.transaction__t', 'finance.budget__t', 'finance.fund__t', 'finance.fiscal_year__t', 'orders.po_line__t', 'orders.purchase_order__t', 'inventory.item__t', 'inventory.holdings_record__t', 'inventory.instance__t', 'inventory.material_type__t', 'inventory.instance_type__t', 'inventory.instance_status__t', 'inventory.instance_format__t', 'inventory.loan_type__t', 'inventory.holdings_type__t', 'inventory.call_number_type__t', 'inventory.location__t', 'inventory.loclibrary__t', 'inventory.loccampus__t', 'inventory.locinstitution__t', 'users.groups__t', 'finance.expense_class__t', 'finance.fund_type__t', 'finance.ledger__t', 'orders.acquisitions_unit__t', 'organizations.organizations__t', 'feesfines.feefines__t', 'feesfines.owners__t'];
    const ENUM_COLUMN_NAMES = ['action', 'loan__action', 'status', 'workflow_status', 'payment_status', 'invoice_line_status', 'record_type', 'request_type', 'item_status', 'transaction_type', 'transaction_action', 'code', 'name', 'group'];
    const ADDITIONAL_SAMPLE_COLUMNS = ['orders.po_line__t' => ['order_format', 'receipt_status'], 'orders.purchase_order__t' => ['order_type', 'close_reason__reason']];

    const PREFERRED_APPROACHES = [
        'folio_source_record.records__t' => ['For MARC field-level queries (find by subject, title, ISBN, check field existence), ALWAYS use marctab.mtNNN tables — e.g. marctab.mt245 for title, marctab.mt300 for physical description. marctab tables are faster and avoid JSON.', 'Use records__t ONLY for record-level status queries: checking deleted=true, additional_info__suppress_discovery, or record_type.', 'NEVER use -> or ->> JSONB operators on parsed_record__content — it is a TEXT column. It stores a JSON string that must be cast with ::jsonb before JSON extraction, but prefer marctab over ever doing this.', 'To find records MISSING a MARC field: NOT EXISTS (SELECT 1 FROM marctab.mtNNN m WHERE m.instance_hrid = inst.hrid). Do NOT use LEFT JOIN ... WHERE m.srs_id IS NULL — NOT EXISTS is cleaner and lets PostgreSQL use Index Only Scan.', 'To join records__t to inventory: external_ids_holder__instance_id = inventory.instance__t.id (UUID stored as text).'],
        'circulation.loan__t' => ['Use ONLY for current-state queries — e.g. what is checked out RIGHT NOW (WHERE status__name = \'Open\').', 'For counting historical checkouts, returns, or renewals, use circulation.audit_loan__t instead. loan__t stores one row per loan that is updated in place.', 'Do NOT use for historic circulation statistics — the return_date and renewal_count only reflect the current/final state.'],
        'circulation.audit_loan__t' => ['PREFERRED for all circulation counts and statistics. One row per loan action.', 'Filter by loan__action: \'checkedout\' or \'checkedOutThroughOverride\' for checkouts; \'checkedin\' for returns; \'renewed\' for renewals.', 'Join to items: JOIN inventory.item__t AS ii ON al.loan__item_id = ii.id.', 'Use loan__loan_date for checkout date. Use created_date for the audit event timestamp.'],
        'invoice.invoice_lines__t' => ['For campus-scoped financial queries, ALWAYS work via the subtable chain:', 'invoice.invoice_lines__t__fund_distributions → orders.po_line__t → orders.purchase_order__t__acq_unit_ids → orders.acquisitions_unit__t.', 'Aggregate iltfd.total * (iltfd.fund_distributions__value * 0.01) for actual spend amount. Never sum invoice header totals (inv.total).'],
        'orders.acquisitions_unit__t' => ['The name column stores 2-letter ABBREVIATION CODES (SC, AC, MH, UM, HC, RP, YB) — NOT full campus names.', 'Always filter with exact match: au.name = \'SC\' for Smith College. Never LOWER(au.name) = LOWER(\'Smith College\').'],
        'finance.transaction__t' => ['Each financial transaction has a transaction_type (Encumbrance, Payment, Credit, Pending payment, Rollover encumbrance) and an amount.', 'For actual spending, filter transaction_type = \'Payment\' or use invoice tables which are pre-joined.'],
    ];

    private $db, $patternsPath, $locationPath, $writeTempFile;
    private $readOnlyConfigured = false;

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

    public static function validateSampleLimit($raw): ?int
    {
        if ($raw === null) return 25;
        if ((!is_string($raw) && !is_int($raw)) || !preg_match('/^[0-9]+$/D', (string)$raw)) return null;
        $limit = (int)$raw;
        return $limit > 0 && $limit < PHP_INT_MAX ? $limit : null;
    }

    public function sample(array $allColumns, int $sampleLimit): array
    {
        if (self::validateSampleLimit($sampleLimit) !== $sampleLimit) throw new \InvalidArgumentException('sampleLimit must be a positive integer whose increment is representable.');
        if (!$allColumns) throw new \RuntimeException('Column discovery returned no tables; data_patterns.json was left unchanged.');

        $diagnostics = [];
        $jsonTextTables = $this->findJsonTextColumns($allColumns, $diagnostics);
        $eligibleNames = [];
        $discoveredNames = [];
        $discoveredTables = [];
        $sampleResults = [];
        $warnings = [];
        $priorityTables = $this->priorityTables();
        $prioritySet = array_fill_keys($priorityTables, true);

        foreach ($allColumns as $tableName => $columns) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) continue;
            if (isset($prioritySet[$tableName])) {
                $tableWarnings = $this->columnWarnings($columns, $jsonTextTables[$tableName] ?? []);
                if ($tableWarnings) $warnings[$tableName] = $tableWarnings;
            } elseif (isset($jsonTextTables[$tableName])) {
                foreach ($jsonTextTables[$tableName] as $name => $_) $warnings[$tableName][$name] = 'TEXT column containing a JSON string. Cast to ::jsonb before JSON operators.';
            }
        }

        foreach ($priorityTables as $tableName) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) continue;
            $eligible = $this->eligibleNames($tableName);
            $eligibleNames[$tableName] = $eligible;
            $columns = isset($allColumns[$tableName]) && is_array($allColumns[$tableName]) ? $allColumns[$tableName] : [];
            if (array_key_exists($tableName, $allColumns) && is_array($allColumns[$tableName])) $discoveredTables[$tableName] = true;
            if (!$columns) continue;
            $tableSql = $this->quoteTable($tableName);

            foreach ($columns as $column) {
                if (!is_array($column) || !isset($column['name'], $column['type'])) continue;
                $name = (string)$column['name'];
                $discoveredNames[$tableName][$name] = true;
                if (!isset($eligible[$name]) || !in_array($column['type'], ['text', 'varchar'], true)) continue;
                try {
                    $quoted = $this->quoteIdentifier($name);
                    $command = $this->samplingCommand('SELECT DISTINCT ' . $quoted . ' FROM ' . $tableSql . ' WHERE ' . $quoted . ' IS NOT NULL ORDER BY ' . $quoted . ' LIMIT :lim');
                    $command->bindValue(':lim', $sampleLimit + 1);
                    $rows = $command->queryColumn();
                    $rows = array_values((array)$rows);
                    $sampleResults[$tableName][$name] = [
                        'values' => array_slice($rows, 0, $sampleLimit),
                        'complete' => count($rows) <= $sampleLimit,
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
            'discoveredTables' => $discoveredTables,
            'jsonTextTables' => $jsonTextTables,
            'sampleResults' => $sampleResults,
            'warnings' => $warnings,
        ];
    }

    public function publish(array $sampling, array $locationOutput): array
    {
        $merged = $this->mergePatterns($sampling);
        $patterns = $merged['patterns'];
        $sampledColumns = array_sum(array_map('count', $sampling['sampleResults']));
        foreach ($patterns as &$info) {
            foreach (['sampleValues', 'sampleComplete', 'columnWarnings'] as $key) {
                if (isset($info[$key])) $info[$key] = (object)$info[$key];
            }
        }
        unset($info);
        $patternOutput = [
            '_note' => 'Auto-generated column type warnings and sample values for AI prompt context. Edit preferredApproach entries manually.',
            '_discovered_at' => date('c'),
            '_tables_with_patterns' => count($patterns),
            'tables' => $patterns,
        ];
        $locationJson = $this->encode($locationOutput, 'location_reference_cache.json');
        $patternsJson = $this->encode($patternOutput, 'data_patterns.json');

        self::publishFiles([
            $this->locationPath => $locationJson,
            $this->patternsPath => $patternsJson,
        ], $this->writeTempFile);

        return [
            'diagnostics' => $merged['diagnostics'],
            'tableCount' => count($patterns),
            'jsonTextTableCount' => count($sampling['jsonTextTables']),
            'sampledColumns' => $sampledColumns,
            'locationReferenceCount' => count($locationOutput['references'] ?? []),
        ];
    }

    public static function publishJson(string $path, array $output): void
    {
        self::publishFiles([$path => self::encode($output, basename($path))]);
    }

    public function missingSampleDiagnostics(array $sampling): array
    {
        $expectedNames = [];
        foreach (self::ADDITIONAL_SAMPLE_COLUMNS as $tableName => $columns) {
            foreach ($columns as $columnName) $expectedNames[$tableName][$columnName] = true;
        }

        foreach ($this->loadExistingPatterns() as $tableName => $info) {
            foreach (['sampleValues', 'sampleComplete'] as $key) {
                foreach (array_keys(is_array($info[$key] ?? null) ? $info[$key] : []) as $columnName) {
                    $expectedNames[$tableName][$columnName] = true;
                }
            }
        }

        $diagnostics = [];
        foreach ($expectedNames as $tableName => $columns) {
            foreach ($columns as $columnName => $_) {
                if (!isset($sampling['eligibleNames'][$tableName][$columnName])
                    || isset($sampling['discoveredNames'][$tableName][$columnName])) continue;
                $kind = isset($sampling['discoveredTables'][$tableName]) ? 'column' : 'table';
                $diagnostics[] = $tableName . '.' . $columnName . ': ' . $kind . ' missing from discovery';
            }
        }
        return $diagnostics;
    }

    private function findJsonTextColumns(array $allColumns, array &$diagnostics): array
    {
        $found = [];
        $skipNames = ['id', 'name', 'code', 'barcode', 'title', 'description', 'note', 'hrid', '__id', 'created_by_user_id', 'updated_by_user_id'];
        foreach ($allColumns as $tableName => $columns) {
            if (FolioSchemaService::isExcludedDataPatternTable($tableName)) continue;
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
                if (!is_array($column) || !isset($column['name'], $column['type']) || !in_array($column['type'], ['text', 'varchar'], true) || in_array($column['name'], $skipNames, true)) continue;
                $name = (string)$column['name'];
                try {
                    $quoted = $this->quoteIdentifier($name);
                    $row = $this->samplingCommand('SELECT ' . $quoted . ' FROM ' . $tableSql . ' WHERE ' . $quoted . " IS NOT NULL AND " . $quoted . " != '' LIMIT 1")->queryOne(\PDO::FETCH_NUM);
                } catch (\Throwable $error) {
                    $diagnostics[] = $tableName . '.' . $name . ': JSON-in-text probe failed: ' . $error->getMessage();
                    continue;
                }
                if ($row === false || $row === null || !isset($row[0])) continue;
                $value = ltrim((string)$row[0]);
                if (strncmp($value, '{', 1) !== 0 && strncmp($value, '[', 1) !== 0) continue;
                json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) $found[$tableName][$name] = true;
            }
        }
        return $found;
    }

    private function samplingCommand(string $sql)
    {
        LdpSqlPolicyService::validate($sql);
        if (!$this->readOnlyConfigured) {
            $this->db->createCommand('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY')->execute();
            $this->readOnlyConfigured = true;
        }
        $command = $this->db->createCommand();
        $command->setRawSql($sql);
        return $command;
    }

    private function columnWarnings(array $columns, array $jsonColumns): array
    {
        $warnings = [];
        foreach ($jsonColumns as $name => $_) {
            $warnings[$name] = 'TEXT column containing a JSON string. Must cast to ::jsonb before using -> or ->> operators. PREFER alternative tables/approaches listed below over parsing this column.';
        }
        foreach ($columns as $column) {
            if (!isset($column['name'], $column['type'])) continue;
            $name = (string)$column['name'];
            if ($column['type'] === 'numeric' && (strpos($name, '_date') !== false || strpos($name, 'date_') !== false)) {
                $warnings[$name] = "NUMERIC type — epoch milliseconds, not a standard timestamp. Do not use DATE() or INTERVAL arithmetic directly; convert with: to_timestamp({$name}::bigint / 1000)";
            }
            if ($column['type'] === 'text' && in_array($name, ['parsed_record__id', 'external_ids_holder__instance_id'], true)) {
                $warnings[$name] = 'TEXT type (UUID stored as text string, NOT a uuid type — do not cast or use uuid operators, join directly with =)';
            }
        }
        return $warnings;
    }

    private function eligibleNames(string $tableName): array
    {
        $names = array_fill_keys(self::ENUM_COLUMN_NAMES, true);
        foreach (self::ADDITIONAL_SAMPLE_COLUMNS[$tableName] ?? [] as $name) $names[$name] = true;
        return $names;
    }

    private function mergePatterns(array $sampling): array
    {
        $patterns = $this->loadExistingPatterns();
        foreach ($patterns as $tableName => &$info) {
            unset($info['sampleComplete']);
        }
        unset($info);

        $diagnostics = $sampling['diagnostics'];

        foreach ($sampling['sampleResults'] as $tableName => $columns) {
            foreach ($columns as $columnName => $result) {
                if (empty($result['values'])) {
                    unset($patterns[$tableName]['sampleValues'][$columnName]);
                } else {
                    if (!isset($patterns[$tableName])) $patterns[$tableName] = [];
                    $patterns[$tableName]['sampleValues'][$columnName] = $result['values'];
                    $patterns[$tableName]['sampleComplete'][$columnName] = $result['complete'];
                }
            }
        }

        foreach ($sampling['warnings'] as $tableName => $warnings) {
            $existing = is_array($patterns[$tableName]['columnWarnings'] ?? null) ? $patterns[$tableName]['columnWarnings'] : [];
            foreach ($warnings as $columnName => $warning) {
                if (!array_key_exists($columnName, $existing)) $existing[$columnName] = $warning;
            }
            if ($existing) {
                if (!isset($patterns[$tableName])) $patterns[$tableName] = [];
                $patterns[$tableName]['columnWarnings'] = $existing;
            }
        }
        foreach (self::PREFERRED_APPROACHES as $tableName => $approaches) {
            if (!isset($patterns[$tableName]['preferredApproach'])) {
                if (!isset($patterns[$tableName])) $patterns[$tableName] = [];
                $patterns[$tableName]['preferredApproach'] = $approaches;
            }
        }
        foreach ($patterns as $tableName => &$info) {
            foreach (['sampleValues', 'sampleComplete', 'columnWarnings'] as $key) if (empty($info[$key])) unset($info[$key]);
            if (!$info) unset($patterns[$tableName]);
        }
        unset($info);

        return ['patterns' => $patterns, 'diagnostics' => $diagnostics];
    }

    private function loadExistingPatterns(): array
    {
        if (!file_exists($this->patternsPath)) return [];
        if (!is_file($this->patternsPath) || !is_readable($this->patternsPath)) throw new \RuntimeException('Existing data_patterns.json cannot be read; it was left unchanged.');
        $contents = @file_get_contents($this->patternsPath);
        $data = $contents === false ? null : FolioSchemaService::decodeDataPatterns($contents);
        if ($data === null) throw new \RuntimeException('Existing data_patterns.json cannot be decoded for merging; it was left unchanged.');
        return $data['tables'];
    }

    private static function encode(array $output, string $name): string
    {
        $json = json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new \RuntimeException('Could not encode ' . $name . ': ' . json_last_error_msg());
        return $json;
    }

    private static function publishFiles(array $files, ?callable $writeTempFile = null): void
    {
        $temporaryPaths = [];
        $renamed = 0;
        try {
            foreach ($files as $path => $json) $temporaryPaths[$path] = self::stageFile($path, $json, $writeTempFile);
            foreach ($temporaryPaths as $path => $temporaryPath) {
                if (!@rename($temporaryPath, $path)) {
                    $message = 'Could not replace artifact atomically: ' . $path;
                    if ($renamed > 0) $message .= '; the caches may differ; rerun data-patterns/generate --force.';
                    throw new \RuntimeException($message);
                }
                unset($temporaryPaths[$path]);
                $renamed++;
            }
        } finally {
            foreach ($temporaryPaths as $temporaryPath) if (file_exists($temporaryPath)) @unlink($temporaryPath);
        }
    }

    private static function stageFile(string $path, string $json, ?callable $writeTempFile): string
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) throw new \RuntimeException('Could not create artifact directory: ' . $directory);
        $exists = file_exists($path);
        if ($exists && !is_file($path)) throw new \RuntimeException('Artifact destination is not a regular file: ' . $path);
        $permissions = $exists ? @fileperms($path) : false;
        if ($exists && $permissions === false) throw new \RuntimeException('Could not read artifact permissions: ' . $path);
        $mode = $permissions === false ? 0644 : ($permissions & 07777);
        $temporaryPath = @tempnam($directory, basename($path) . '.tmp.');
        if ($temporaryPath === false) throw new \RuntimeException('Could not create a temporary artifact in ' . $directory);
        try {
            if (realpath(dirname($temporaryPath)) !== realpath($directory)) throw new \RuntimeException('Temporary artifact was not created in the destination directory.');
            $written = $writeTempFile === null
                ? @file_put_contents($temporaryPath, $json)
                : call_user_func($writeTempFile, $temporaryPath, $json);
            if ($written !== strlen($json) || !@chmod($temporaryPath, $mode)) throw new \RuntimeException('Could not write the complete artifact or set its permissions.');
            return $temporaryPath;
        } catch (\Throwable $error) {
            if (file_exists($temporaryPath)) @unlink($temporaryPath);
            throw $error;
        }
    }

    private function quoteTable(string $tableName): string
    {
        $parts = explode('.', $tableName);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') throw new \InvalidArgumentException('Expected a schema-qualified table name.');
        return $this->quoteIdentifier($parts[0]) . '.' . $this->quoteIdentifier($parts[1]);
    }

    private function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
