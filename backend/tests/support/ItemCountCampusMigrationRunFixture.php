<?php

require_once __DIR__ . '/SeedSqlLiteralDecoder.php';
require_once __DIR__ . '/HoldingslessReportFixture.php';
require_once __DIR__ . '/CatalogingSharedRecordReportFixture.php';
require_once __DIR__ . '/AcquisitionsInvoiceStatusReportFixture.php';
require_once __DIR__ . '/AcquisitionsOpenOrdersReportFixture.php';
require_once __DIR__ . '/AcquisitionsMissingUnitReportFixture.php';
require_once __DIR__ . '/BudgetYearExpenseClassReportFixture.php';

function rpt044RunReportArray($report): array
{
    $result = [];
    foreach (['slug', 'name', 'description', 'help_text', 'category', 'sql_template', 'parameters', 'data_source', 'execution_config', 'composite_config', 'default_limit', 'is_active', 'created_by'] as $field) {
        $result[$field] = $report->$field ?? null;
    }
    return $result;
}

function rpt044RunMarcDefinition(string $path, string $slug): array
{
    $sql = (string)file_get_contents($path);
    $pattern = "/VALUES \\(\\n  '" . preg_quote($slug, '/') . "',\\n  '([^']+)',.*?\\n  '(WITH target_instances AS MATERIALIZED \\(.*?LIMIT 100001)',\\n  '(\\[.*?\\])',\\n  'folio',\\n  '(\\{.*?\\})',\\n  100000,\\n  1,\\n  'manual'\\n\\)/s";
    if (preg_match($pattern, $sql, $matches) !== 1) {
        throw new RuntimeException('Could not load current MARC report fixture: ' . $slug);
    }
    return [
        'slug' => $slug, 'name' => $matches[1], 'category' => 'cataloging',
        'sql_template' => seedReportPolicyDecode($matches[2]), 'parameters' => seedReportPolicyDecode($matches[3]),
        'data_source' => 'folio', 'execution_config' => seedReportPolicyDecode($matches[4]),
        'default_limit' => 100000, 'is_active' => 1, 'created_by' => 'manual',
    ];
}

function rpt044RunMultiLocationDefinition(array $definition): array
{
    $migration = (string)file_get_contents(__DIR__ . '/../../../mysql/migrations/042_cataloging_marc_multi_location.sql');
    if (preg_match("/SET\\n.*?  `sql_template` = '(WITH target_instances AS MATERIALIZED \\(.*?LIMIT 100001)',\\n  `parameters` = '(\\[.*?\\])',\\n/s", $migration, $matches) !== 1) {
        throw new RuntimeException('Could not load the current multi-location MARC report fixture.');
    }
    $definition['sql_template'] = seedReportPolicyDecode($matches[1]);
    $definition['parameters'] = seedReportPolicyDecode($matches[2]);
    return $definition;
}

function rpt044RunCurrentReportMap(): array
{
    $migrationDir = __DIR__ . '/../../../mysql/migrations';
    $map = [
        'marc-bibliographic-records-missing-tag' => rpt044RunMultiLocationDefinition(rpt044RunMarcDefinition($migrationDir . '/040_cataloging_marc_missing_tag_report.sql', 'marc-bibliographic-records-missing-tag')),
        'marc-field-indicator-content-finder' => rpt044RunMarcDefinition($migrationDir . '/043_cataloging_marc_field_finder.sql', 'marc-field-indicator-content-finder'),
    ];
    $previousApp = \Yii::$app;
    \Yii::$app = new Rpt044FixtureApplication();
    try {
        foreach ([
            holdingslessReportFixture(), sharedRecordReportFixture(), acquisitionsInvoiceStatusReportFixture(),
            acquisitionsOpenOrdersReportFixture(), budgetYearExpenseClassReportFixture(),
        ] as $report) {
            $map[$report->slug] = rpt044RunReportArray($report);
        }
        $map['orders-missing-acquisitions-unit'] = acquisitionsMissingUnitReportSeed();
    } finally {
        \Yii::$app = $previousApp;
    }
    return $map;
}

class Rpt044FixtureApplication
{
    public function getDb()
    {
        return new Rpt044FixtureDatabase();
    }
}

class Rpt044FixtureDatabase
{
    public function getSchema()
    {
        return $this;
    }

    public function getTableSchema($table)
    {
        $fields = ['id', 'slug', 'name', 'description', 'help_text', 'category', 'sql_template', 'parameters', 'data_source', 'execution_config', 'composite_config', 'default_limit', 'is_active', 'created_by'];
        return new Rpt044FixtureTableSchema($fields);
    }
}

class Rpt044FixtureTableSchema
{
    public $columns;

    public function __construct(array $fields)
    {
        $this->columns = array_fill_keys($fields, new stdClass());
    }

    public function getColumnNames(): array
    {
        return array_keys($this->columns);
    }
}

class Rpt044RunSchema
{
    public $ledgerExists = true;

    public function getTableSchema($table, $refresh = false)
    {
        if ($table === 'schema_migrations' && !$this->ledgerExists) return null;
        if ($table === 'acrl_statistics') return null;
        $columns = [];
        if ($table === 'report_templates') {
            foreach (['help_text', 'execution_config', 'category', 'data_source', 'composite_config'] as $column) $columns[$column] = new stdClass();
        } elseif ($table === 'report_expense_allocations') {
            $columns['expense_class_code'] = new stdClass();
        }
        return (object)['columns' => $columns];
    }
}

class Rpt044RunDatabase
{
    public $schema;
    public $report;
    public $currentReports;
    public $ledger = [];
    public $writes = [];
    public $executed = [];

    public function __construct(array $report)
    {
        $this->schema = new Rpt044RunSchema();
        $this->report = $report;
        $this->currentReports = rpt044RunCurrentReportMap();
    }

    public function createCommand($sql = null, array $params = [])
    {
        return new Rpt044RunCommand($this, $sql, $params);
    }
}

class Rpt044RunCommand
{
    private $db;
    private $sql;
    private $params;
    private $insert;

    public function __construct(Rpt044RunDatabase $db, $sql, array $params)
    {
        $this->db = $db;
        $this->sql = $sql;
        $this->params = $params;
    }

    public function insert($table, array $values)
    {
        $this->insert = [$table, $values];
        return $this;
    }

    public function setRawSql(string $sql)
    {
        $this->sql = $sql;
        return $this;
    }

    public function queryAll(): array
    {
        if (strpos((string)$this->sql, 'FROM schema_migrations') !== false) return $this->db->ledger;
        if (strpos((string)$this->sql, 'information_schema.COLUMNS') !== false && ($this->params[':tableName'] ?? '') === 'query_jobs') {
            return [['COLUMN_TYPE' => 'char(40)', 'DATA_TYPE' => 'char', 'IS_NULLABLE' => 'YES']];
        }
        if (strpos((string)$this->sql, 'information_schema.STATISTICS') !== false && ($this->params[':indexName'] ?? '') === 'idx_query_jobs_history_group') {
            return $this->indexRows(['user_id', 'history_group_key', 'created_at'], 1);
        }
        if (strpos((string)$this->sql, 'information_schema.COLUMNS') !== false && ($this->params[':table'] ?? '') === 'visualization_history_version') {
            return [
                ['COLUMN_NAME' => 'id', 'DATA_TYPE' => 'tinyint', 'IS_NULLABLE' => 'NO'],
                ['COLUMN_NAME' => 'version', 'DATA_TYPE' => 'bigint', 'IS_NULLABLE' => 'NO'],
            ];
        }
        if (strpos((string)$this->sql, 'information_schema.COLUMNS') !== false && ($this->params[':table'] ?? '') === 'visualization_history') return $this->visualizationColumns();
        if (strpos((string)$this->sql, 'information_schema.STATISTICS') !== false && ($this->params[':table'] ?? '') === 'visualization_history') {
            return $this->indexRows(['acq_unit_code', 'kind', 'fiscal_year_end'], 0);
        }
        if (strpos((string)$this->sql, 'FROM visualization_history WHERE') !== false) {
            $rows = [];
            for ($year = 2007; $year <= 2022; $year++) $rows[] = ['kind' => 'purchases', 'fiscal_year_end' => $year];
            for ($year = 2011; $year <= 2024; $year++) $rows[] = ['kind' => 'budget', 'fiscal_year_end' => $year];
            return $rows;
        }
        return [];
    }

    private function indexRows(array $columns, int $nonUnique): array
    {
        $rows = [];
        foreach ($columns as $index => $column) $rows[] = ['NON_UNIQUE' => $nonUnique, 'SEQ_IN_INDEX' => $index + 1, 'COLUMN_NAME' => $column, 'SUB_PART' => null];
        return $rows;
    }

    private function visualizationColumns(): array
    {
        $columns = [
            ['id', 'int', 'int', 'NO', null, 10, 0, 'auto_increment'],
            ['acq_unit_code', 'varchar(50)', 'varchar', 'NO', 50, null, null, ''],
            ['kind', "enum('purchases','budget')", 'enum', 'NO', 9, null, null, ''],
            ['fiscal_year_end', 'smallint(5)', 'smallint', 'NO', null, 5, 0, ''],
            ['total_amount', 'decimal(14,2)', 'decimal', 'NO', null, 14, 2, ''],
            ['electronic_amount', 'decimal(14,2)', 'decimal', 'YES', null, 14, 2, ''],
            ['physical_amount', 'decimal(14,2)', 'decimal', 'YES', null, 14, 2, ''],
            ['note', 'varchar(255)', 'varchar', 'YES', 255, null, null, ''],
            ['updated_by', 'int', 'int', 'YES', null, 10, 0, ''],
            ['updated_at', 'timestamp', 'timestamp', 'NO', null, null, null, ''],
            ['deleted_at', 'datetime', 'datetime', 'YES', null, null, null, ''],
            ['deleted_by', 'int', 'int', 'YES', null, 10, 0, ''],
        ];
        $rows = [];
        foreach ($columns as $column) $rows[] = ['COLUMN_NAME' => $column[0], 'COLUMN_TYPE' => $column[1], 'DATA_TYPE' => $column[2], 'IS_NULLABLE' => $column[3], 'CHARACTER_MAXIMUM_LENGTH' => $column[4], 'NUMERIC_PRECISION' => $column[5], 'NUMERIC_SCALE' => $column[6], 'EXTRA' => $column[7]];
        return $rows;
    }

    public function queryOne()
    {
        $sql = (string)$this->sql;
        if (strpos($sql, 'information_schema.COLUMNS') !== false) {
            return ['COLUMN_TYPE' => "enum('acquisitions','circulation','inventory','finance','users','cataloging','other')"];
        }
        if (strpos($sql, 'FROM report_templates') !== false) {
            if (strpos($sql, 'id = 34') !== false) return ['sql_template' => 'UPPER(BTRIM(ect.code)) AS "Expense Code"'];
            $slug = $this->params[':slug'] ?? null;
            if ($slug === 'acrl-statistics') return null;
            if ($slug === 'pol-report') return ['is_active' => 0];
            if ($slug === ($this->db->report['slug'] ?? null)) return $this->db->report;
            return $this->db->currentReports[$slug] ?? null;
        }
        if (strpos($sql, 'information_schema.TABLES') !== false) return ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'];
        return null;
    }

    public function queryScalar()
    {
        if (strpos((string)$this->sql, 'information_schema.COLUMNS') !== false && ($this->params[':table'] ?? '') === 'report_expense_allocations') return 32;
        if (strpos((string)$this->sql, 'visualization_history_version WHERE id = 1') !== false) return 1;
        if (strpos((string)$this->sql, 'information_schema') !== false) return 1;
        if (strpos((string)$this->sql, 'report_templates') !== false) return 1;
        return 1;
    }

    public function execute(): int
    {
        if ($this->insert !== null) {
            if ($this->insert[0] === 'schema_migrations') {
                $this->db->ledger[] = $this->insert[1];
                $this->db->writes[] = 'ledger:' . $this->insert[1]['filename'];
            }
            return 1;
        }
        $sql = (string)$this->sql;
        if (stripos($sql, 'UPDATE report_templates') === 0) {
            $this->db->executed[] = $sql;
            $changed = 0;
            if (strpos($sql, 'sql_template = REPLACE(') !== false) {
                $newSql = str_replace('inventory."loc-campus__t"', 'inventory.loccampus__t', $this->db->report['sql_template']);
                if ($newSql !== $this->db->report['sql_template']) { $this->db->report['sql_template'] = $newSql; $changed++; }
            } else {
                $rawParameters = $this->db->report['parameters'];
                $parameters = is_array(json_decode($rawParameters)) ? json_decode($rawParameters, true) : [];
                $matches = [];
                foreach ($parameters as $index => $parameter) {
                    if (is_string($parameter['name'] ?? null) && strcasecmp($parameter['name'], 'campusName') === 0) $matches[] = $index;
                }
                if (count($matches) === 1 && ($parameters[$matches[0]]['name'] ?? null) === 'campusName'
                    && is_string($parameters[$matches[0]]['options_sql'] ?? null)
                    && strpos($parameters[$matches[0]]['options_sql'], 'inventory."loc-campus__t"') !== false) {
                    $parameters[$matches[0]]['options_sql'] = str_replace('inventory."loc-campus__t"', 'inventory.loccampus__t', $parameters[$matches[0]]['options_sql']);
                    $this->db->report['parameters'] = json_encode($parameters);
                    $changed++;
                }
            }
            if ($changed > 0) $this->db->writes[] = 'report';
            return $changed;
        }
        if (stripos($sql, 'CREATE TABLE IF NOT EXISTS schema_migrations') !== 0 && $sql !== '') $this->db->executed[] = $sql;
        return 0;
    }
}
