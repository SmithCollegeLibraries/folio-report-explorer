<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

// Optional engine checks use INVENTORY_REPORT_TEST_MYSQL_ADMIN_DSN/USER/PASSWORD or
// INVENTORY_REPORT_TEST_MARIADB_ADMIN_DSN/USER/PASSWORD and INVENTORY_REPORT_TEST_ALLOW_SCHEMA_CREATE=1.
// If those engine variables are absent, the offline checks run and each engine prints SKIP.
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/MigrationService.php';
require_once __DIR__ . '/../services/InventoryReportMigrationRecognitionService.php';
require_once __DIR__ . '/../services/LdpSqlPolicyService.php';
require_once __DIR__ . '/../models/ReportTemplate.php';
require_once __DIR__ . '/../models/QueryJob.php';
require_once __DIR__ . '/../commands/ExportWorkerController.php';
require_once __DIR__ . '/support/InventoryReportMigrationDefinition.php';
require_once __DIR__ . '/support/ItemCountCampusReportFixture.php';
require_once __DIR__ . '/support/ItemCountCampusMigrationRunFixture.php';

function inventoryReportAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function inventoryReportAssertSame($expected, $actual, string $message): void
{
    inventoryReportAssert($expected === $actual, $message
        . "\nExpected: " . var_export($expected, true)
        . "\nActual: " . var_export($actual, true));
}

function inventoryReportNormalizeJsonValue($value)
{
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $nested) {
        $value[$key] = inventoryReportNormalizeJsonValue($nested);
    }
    $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
    if (!$isList) {
        ksort($value);
    }
    return $value;
}

$jsonOrderLeft = json_decode('{"name":"collection-size","nested":{"a":1,"b":2},"list":[{"x":"first","y":"one"},{"x":"second","y":"two"}]}', true);
$jsonOrderRight = json_decode('{"list":[{"y":"one","x":"first"},{"y":"two","x":"second"}],"nested":{"b":2,"a":1},"name":"collection-size"}', true);
inventoryReportAssertSame(
    inventoryReportNormalizeJsonValue($jsonOrderLeft),
    inventoryReportNormalizeJsonValue($jsonOrderRight),
    'JSON comparison ignores object-key order recursively.'
);
$reorderedJsonList = json_decode('{"name":"collection-size","nested":{"a":1,"b":2},"list":[{"x":"second","y":"two"},{"x":"first","y":"one"}]}', true);
inventoryReportAssert(
    inventoryReportNormalizeJsonValue($jsonOrderLeft) !== inventoryReportNormalizeJsonValue($reorderedJsonList),
    'JSON comparison preserves list order and exact values.'
);

function inventoryReportTemplatesSchemaSql(): string
{
    $initSql = file_get_contents(__DIR__ . '/../../mysql/init.sql');
    if (!is_string($initSql) || preg_match(
        '/CREATE TABLE IF NOT EXISTS report_templates \([\s\S]*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',
        $initSql,
        $matches
    ) !== 1) {
        throw new RuntimeException('Could not find the canonical report_templates definition in mysql/init.sql.');
    }
    return rtrim($matches[0], ';');
}

function inventoryReportTemporaryMigrationDirectory(array $migrationPaths): string
{
    $directory = sys_get_temp_dir() . '/rpt045-migrations-' . bin2hex(random_bytes(5));
    if (!mkdir($directory, 0775, true)) {
        throw new RuntimeException('Could not create a temporary RPT-045 migration directory.');
    }
    foreach ($migrationPaths as $migrationPath) {
        if (!copy($migrationPath, $directory . '/' . basename($migrationPath))) {
            throw new RuntimeException('Could not copy a migration into the temporary RPT-045 directory.');
        }
    }
    return $directory;
}

class Rpt045MigrationDatabase extends Rpt044RunDatabase
{
    public $inventoryLookups = [];

    public function createCommand($sql = null, array $params = [])
    {
        if (stripos((string)$sql, 'SELECT slug FROM report_templates WHERE slug = :slug') === 0) {
            return new Rpt045MigrationRecognitionCommand($this, $sql, $params);
        }
        return parent::createCommand($sql, $params);
    }
}

class Rpt045MigrationRecognitionCommand
{
    private $db;
    private $sql;
    private $params;

    public function __construct(Rpt045MigrationDatabase $db, $sql, array $params)
    {
        $this->db = $db;
        $this->sql = $sql;
        $this->params = $params;
    }

    public function queryScalar()
    {
        inventoryReportAssert(strpos($this->sql, 'LIMIT 1') !== false, 'Recognition limits the slug lookup to one row.');
        $slug = $this->params[':slug'] ?? null;
        $this->db->inventoryLookups[] = [$slug, $this->db->report['slug'] ?? null, isset($this->db->currentReports[$slug])];
        if (($this->db->report['slug'] ?? null) === $slug || isset($this->db->currentReports[$slug])) {
            return $slug;
        }
        return false;
    }
}

class Rpt045ReportTemplate extends app\models\ReportTemplate
{
    public $slug;
    public $sql_template;
    public $parameters;
    public $default_limit;
}

class Rpt045QueryJob extends app\models\QueryJob
{
    public $metadata;
    public $sql_text;

    public function getDecodedMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }
}

$migrationPath = __DIR__ . '/../../mysql/migrations/077_collection_size_report.sql';
$migration = file_get_contents($migrationPath);
inventoryReportAssert(is_string($migration), 'Read migration 077.');
$definition = inventoryReportLoadDefinition($migrationPath);
$expectedColumns = [
    'slug', 'name', 'description', 'help_text', 'category', 'sql_template', 'parameters',
    'data_source', 'default_limit', 'is_active', 'created_by',
];
inventoryReportAssertSame($expectedColumns, array_keys($definition), 'The guarded insert declares the complete report definition.');
inventoryReportAssertSame('collection-size', $definition['slug'], 'The migration inserts the RPT-045 slug.');
inventoryReportAssertSame('inventory', $definition['category'], 'The report is in the inventory category.');
inventoryReportAssertSame('folio', $definition['data_source'], 'The report runs against FOLIO.');
inventoryReportAssertSame(10000, $definition['default_limit'], 'The grouped report has a 10000-row cap.');
inventoryReportAssertSame(1, $definition['is_active'], 'The report is active when first installed.');
inventoryReportAssertSame('manual', $definition['created_by'], 'The migration marks the report as manually created.');
inventoryReportAssert(strpos($migration, '\\') === false, 'Migration SQL uses no backslash string escapes.');
inventoryReportAssert(strpos(inventoryReportTemplatesSchemaSql(), 'created_at DATETIME DEFAULT CURRENT_TIMESTAMP') !== false, 'The engine test table uses the canonical timestamp defaults.');
inventoryReportAssert(count(app\services\MigrationService::splitSqlStatements($migration)) === 1, 'The migration has one independently guarded report insert.');
inventoryReportAssert(strpos($migration, "WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'collection-size')") !== false, 'The report insert only fills a missing slug.');
$riskMethod = new ReflectionMethod(app\services\MigrationService::class, 'nonIdempotentRiskReasons');
if (PHP_VERSION_ID < 80100) {
    $riskMethod->setAccessible(true);
}
inventoryReportAssertSame([], $riskMethod->invoke(null, $migration), 'Migration 077 has no reported non-idempotent risks.');

$parameters = json_decode($definition['parameters'], true);
inventoryReportAssert(is_array($parameters), 'Decode report parameters from the inserted definition.');
$parameterNames = array_column($parameters, 'name');
inventoryReportAssertSame(['college', 'groupBy', 'library', 'materialType', 'itemStatus', 'includeSuppressed'], $parameterNames, 'The report uses the required and optional parameter contract.');
$expectedStatuses = [
    'Available', 'Checked out', 'Missing', 'Long missing', 'Aged to lost', 'Declared lost', 'Lost and paid',
    'Claimed returned', 'In process', 'In process (non-requestable)', 'In transit', 'Awaiting pickup',
    'Awaiting delivery', 'Paged', 'On order', 'Order closed', 'Restricted', 'Unavailable', 'Unknown',
    'Withdrawn', 'Intellectual item',
];
$statusRows = [];
foreach ($expectedStatuses as $index => $status) {
    $statusRows[] = "('{$status}', '{$status}', {$index})";
}
inventoryReportAssertSame(
    'SELECT value, label FROM (VALUES ' . implode(', ', $statusRows) . ') AS choices(value, label, sort) ORDER BY sort',
    $parameters[4]['options_sql'],
    'Item-status options match the fixed RPT-046 list and order.'
);
foreach ($parameters as $parameter) {
    if (($parameter['type'] ?? null) === 'select') {
        inventoryReportAssert(!empty($parameter['options_sql']), 'Every select defines options_sql: ' . $parameter['name']);
        inventoryReportAssert(!isset($parameter['options']), 'Select choices are loaded from options_sql: ' . $parameter['name']);
        app\services\LdpSqlPolicyService::validate($parameter['options_sql']);
    }
}
$collegeOptions = $parameters[0]['options_sql'];
inventoryReportAssert(strpos($collegeOptions, "''::text AS value") !== false
    && strpos($collegeOptions, "'Choose a college'") !== false
    && strpos($collegeOptions, "'__all__', 'All colleges'") !== false
    && strpos($collegeOptions, 'campus.id::text') !== false,
    'College options start with the required placeholder, then All colleges, then text campus ids.');
inventoryReportAssert(!array_key_exists('default', $parameters[0]), 'College has no selected default.');
inventoryReportAssertSame('library', $parameters[1]['default'], 'Library is the default grouping.');
inventoryReportAssertSame('no', $parameters[5]['default'], 'Suppressed items are excluded by default.');
$libraryOptions = $parameters[2]['options_sql'];
inventoryReportAssert(strpos($libraryOptions, 'library.campus_id') !== false && strpos($libraryOptions, 'MIN(') === false, 'Library option campus labels come from each library row.');

$report = new Rpt045ReportTemplate();
$report->sql_template = $definition['sql_template'];
$report->parameters = $definition['parameters'];
$report->slug = $definition['slug'];
$report->default_limit = $definition['default_limit'];
inventoryReportAssert(preg_match('/ORDER BY [\s\S]+\nLIMIT 10000$/', $report->sql_template) === 1, 'The report ends in a deterministic outer numeric LIMIT.');
$sampleInputs = [
    'college' => '__all__', 'groupBy' => 'library', 'library' => '', 'materialType' => '',
    'itemStatus' => '', 'includeSuppressed' => 'no',
];
$bound = $report->bindParams($sampleInputs);
app\services\LdpSqlPolicyService::validate($bound['sql']);
$worker = (new ReflectionClass(app\commands\ExportWorkerController::class))->newInstanceWithoutConstructor();
$job = new Rpt045QueryJob();
$job->metadata = null;
$job->sql_text = $bound['sql'];
$prepareExportSql = new ReflectionMethod($worker, 'prepareExportSql');
if (PHP_VERSION_ID < 80100) {
    $prepareExportSql->setAccessible(true);
}
$exportSql = $prepareExportSql->invoke($worker, $job, 500000);
app\services\LdpSqlPolicyService::validate($exportSql);
inventoryReportAssertSame($bound['sql'], $exportSql, 'The worker keeps the report ordering and 10000-row cap in the export SQL.');

$previousApp = \Yii::$app;
\Yii::$app = (object)['response' => (object)['statusCode' => 200]];
try {
    $missingCollege = app\services\ReportRunService::run($report, ['params' => ['college' => '']], 1, []);
    inventoryReportAssertSame(400, \Yii::$app->response->statusCode, 'ReportRunService refuses a blank required college.');
    inventoryReportAssertSame(['error' => 'Missing required parameters: College'], $missingCollege, 'The required college refusal uses the existing 400 response.');
} finally {
    \Yii::$app = $previousApp;
}

$currentReport = [
    'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(),
    'parameters' => json_encode(rpt044ExpectedParameters('SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name')),
];
$unmapped = app\services\InventoryReportMigrationRecognitionService::migrationAppearsApplied(
    new Rpt045MigrationDatabase($currentReport), '076_item_count_campus_table.sql'
);
inventoryReportAssertSame(false, $unmapped, 'The inventory report map recognizes only its own migrations.');
$missingDb = new Rpt045MigrationDatabase($currentReport);
inventoryReportAssertSame(false, app\services\InventoryReportMigrationRecognitionService::migrationAppearsApplied($missingDb, '077_collection_size_report.sql'), 'An incomplete mapped slug is not recognized.');
$missingDb->currentReports['collection-size'] = ['slug' => 'collection-size'];
inventoryReportAssertSame(true, app\services\InventoryReportMigrationRecognitionService::migrationAppearsApplied($missingDb, '077_collection_size_report.sql'), 'A complete mapped slug is recognized.');

$migrationDirectory = inventoryReportTemporaryMigrationDirectory([$migrationPath]);
try {
    $completeDb = new Rpt045MigrationDatabase($currentReport);
    $completeDb->currentReports['collection-size'] = ['slug' => 'collection-size'];
    $currentMethod = new ReflectionMethod(app\services\MigrationService::class, 'databaseAppearsCurrent');
    if (PHP_VERSION_ID < 80100) {
        $currentMethod->setAccessible(true);
    }
    inventoryReportAssert((bool)$currentMethod->invoke(null, $completeDb), 'The RPT-044 mock schema enters the empty-ledger baseline path.');
    $completeRun = app\services\MigrationService::run($completeDb, $migrationDirectory, false);
    inventoryReportAssert(in_array('077_collection_size_report.sql', $completeRun['baselined'], true), 'An empty-ledger run baselines 077 when all mapped slugs exist.');
    inventoryReportAssertSame([], $completeDb->executed, 'A complete 077 baseline does not execute its migration.');
    inventoryReportAssertSame(1, count(array_filter($completeDb->ledger, function ($row) { return $row['filename'] === '077_collection_size_report.sql'; })), 'A complete empty-ledger baseline records 077 once.');

    $incompleteDb = new Rpt045MigrationDatabase($currentReport);
    inventoryReportAssertSame(false, app\services\InventoryReportMigrationRecognitionService::migrationAppearsApplied($incompleteDb, '077_collection_size_report.sql'), 'The missing-report mock stays incomplete before the migration run.');
    $migrationRecognition = new ReflectionMethod(app\services\MigrationService::class, 'migrationAppearsApplied');
    if (PHP_VERSION_ID < 80100) {
        $migrationRecognition->setAccessible(true);
    }
    inventoryReportAssertSame(false, $migrationRecognition->invoke(null, $incompleteDb, '077_collection_size_report.sql'), 'MigrationService dispatches missing 077 to the inventory recognition map.');
    $incompleteRun = app\services\MigrationService::run($incompleteDb, $migrationDirectory, false);
    inventoryReportAssert(in_array('077_collection_size_report.sql', $incompleteRun['applied'], true), 'An empty-ledger run applies 077 when its mapped slug is missing: ' . json_encode([$incompleteRun, $incompleteDb->currentReports['collection-size'] ?? null, $incompleteDb->inventoryLookups]));
    inventoryReportAssertSame(app\services\MigrationService::splitSqlStatements($migration), $incompleteDb->executed, 'The empty-ledger run executes the actual 077 migration statements.');
    inventoryReportAssertSame(1, count(array_filter($incompleteDb->ledger, function ($row) { return $row['filename'] === '077_collection_size_report.sql'; })), 'An incomplete empty-ledger run records 077 once.');

    $dryRunDb = new Rpt045MigrationDatabase($currentReport);
    $dryRun = app\services\MigrationService::run($dryRunDb, $migrationDirectory, true);
    inventoryReportAssert(in_array('077_collection_size_report.sql', $dryRun['applied'], true), 'An incomplete empty-ledger dry run lists 077 as to-apply.');
    inventoryReportAssertSame([], $dryRunDb->executed, 'An empty-ledger dry run executes no report migration SQL.');
    inventoryReportAssertSame([], $dryRunDb->ledger, 'An empty-ledger dry run records no migration rows.');
    inventoryReportAssertSame([], $dryRunDb->writes, 'An empty-ledger dry run makes no mock database writes.');

    $ordinaryDb = new Rpt045MigrationDatabase($currentReport);
    $ordinaryDb->ledger = [['filename' => '000_previous.sql', 'checksum' => str_repeat('a', 64)]];
    $ordinary = app\services\MigrationService::run($ordinaryDb, $migrationDirectory, false);
    inventoryReportAssert(in_array('077_collection_size_report.sql', $ordinary['applied'], true), 'An ordinary-ledger run applies 077 when the mapped slug is missing.');
    inventoryReportAssertSame(app\services\MigrationService::splitSqlStatements($migration), $ordinaryDb->executed, 'The ordinary-ledger path executes the guarded insert.');

    $recordedDb = new Rpt045MigrationDatabase($currentReport);
    $recordedDb->ledger = [['filename' => '077_collection_size_report.sql', 'checksum' => hash_file('sha256', $migrationPath)]];
    $recorded = app\services\MigrationService::run($recordedDb, $migrationDirectory, false);
    inventoryReportAssertSame(['077_collection_size_report.sql'], $recorded['skipped'], 'A recorded 077 is skipped even when its report row is absent.');
    inventoryReportAssertSame([], $recordedDb->executed, 'A recorded migration does not execute after report deletion.');

    $ordinaryCompleteDb = new Rpt045MigrationDatabase($currentReport);
    $ordinaryCompleteDb->currentReports['collection-size'] = ['slug' => 'collection-size'];
    $ordinaryCompleteDb->ledger = [['filename' => '000_previous.sql', 'checksum' => str_repeat('b', 64)]];
    $ordinaryComplete = app\services\MigrationService::run($ordinaryCompleteDb, $migrationDirectory, false);
    inventoryReportAssertSame(['077_collection_size_report.sql'], $ordinaryComplete['baselined'], 'An ordinary-ledger run baselines a complete mapped migration.');
    inventoryReportAssertSame([], $ordinaryCompleteDb->executed, 'An ordinary complete baseline does not execute the migration.');
} finally {
    foreach (glob($migrationDirectory . '/*.sql') as $path) {
        unlink($path);
    }
    rmdir($migrationDirectory);
}

$legacyRecognition = new ReflectionMethod(app\services\MigrationService::class, 'migrationAppearsApplied');
if (PHP_VERSION_ID < 80100) {
    $legacyRecognition->setAccessible(true);
}
inventoryReportAssert($legacyRecognition->invoke(null, new Rpt045MigrationDatabase($currentReport), '076_item_count_campus_table.sql'), 'The pre-existing RPT-044 076 recognition remains active.');

$oldCampusOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory."loc-campus__t" ORDER BY name';
$staleCampusReport = [
    'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(true),
    'parameters' => json_encode(rpt044ExpectedParameters($oldCampusOptions)),
];
$stale076Db = new Rpt045MigrationDatabase($staleCampusReport);
$stale076Db->currentReports['collection-size'] = ['slug' => 'collection-size'];
inventoryReportAssertSame(false, $legacyRecognition->invoke(null, $stale076Db, '076_item_count_campus_table.sql'), 'A stale item-count report does not recognize migration 076 as applied.');

$migration076Path = __DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql';
$combinedMigrationDirectory = inventoryReportTemporaryMigrationDirectory([$migration076Path, $migrationPath]);
try {
    $combinedDb = new Rpt045MigrationDatabase($staleCampusReport);
    $combinedDb->currentReports['collection-size'] = ['slug' => 'collection-size'];
    $combinedRun = app\services\MigrationService::run($combinedDb, $combinedMigrationDirectory, false);
    inventoryReportAssertSame(['076_item_count_campus_table.sql'], $combinedRun['applied'], 'An empty-ledger run applies stale 076.');
    inventoryReportAssertSame(['077_collection_size_report.sql'], $combinedRun['baselined'], 'The same empty-ledger run baselines current 077.');
    inventoryReportAssertSame(
        app\services\MigrationService::splitSqlStatements(file_get_contents($migration076Path)),
        $combinedDb->executed,
        'The stale 076 path executes its real migration statements.'
    );
    inventoryReportAssertSame(['076_item_count_campus_table.sql', '077_collection_size_report.sql'], array_column($combinedDb->ledger, 'filename'), 'The combined run records 076 and 077 once each.');

    $combinedDryDb = new Rpt045MigrationDatabase($staleCampusReport);
    $combinedDryDb->currentReports['collection-size'] = ['slug' => 'collection-size'];
    $combinedDryRun = app\services\MigrationService::run($combinedDryDb, $combinedMigrationDirectory, true);
    inventoryReportAssertSame(['076_item_count_campus_table.sql'], $combinedDryRun['applied'], 'The empty-ledger dry run reports stale 076 as to-apply.');
    inventoryReportAssertSame(['077_collection_size_report.sql'], $combinedDryRun['baselined'], 'The empty-ledger dry run recognizes current 077.');
    inventoryReportAssertSame([], $combinedDryDb->executed, 'The combined dry run executes no migration SQL.');
    inventoryReportAssertSame([], $combinedDryDb->ledger, 'The combined dry run records no migration rows.');
    inventoryReportAssertSame([], $combinedDryDb->writes, 'The combined dry run makes no mock database writes.');
    inventoryReportAssertSame($staleCampusReport, $combinedDryDb->report, 'The combined dry run leaves the stale 076 report unchanged.');
} finally {
    foreach (glob($combinedMigrationDirectory . '/*.sql') as $path) {
        unlink($path);
    }
    rmdir($combinedMigrationDirectory);
}

echo "PASS: RPT-045 report definition, SQL policy, export cap and migration recognition\n";

function inventoryReportEngineConnection(string $dsn, string $user, string $password): yii\db\Connection
{
    $databaseConfig = require __DIR__ . '/../config/db.php';
    $db = new yii\db\Connection([
        'dsn' => $dsn, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4',
        'schemaMap' => $databaseConfig['schemaMap'],
    ]);
    $db->open();
    return $db;
}

function inventoryReportEngineAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$engineConfigs = [
    'MySQL 8.0' => [
        'dsn' => getenv('INVENTORY_REPORT_TEST_MYSQL_ADMIN_DSN'),
        'user' => getenv('INVENTORY_REPORT_TEST_MYSQL_ADMIN_USER'),
        'password' => getenv('INVENTORY_REPORT_TEST_MYSQL_ADMIN_PASSWORD'),
    ],
    'MariaDB 10.3.39' => [
        'dsn' => getenv('INVENTORY_REPORT_TEST_MARIADB_ADMIN_DSN'),
        'user' => getenv('INVENTORY_REPORT_TEST_MARIADB_ADMIN_USER'),
        'password' => getenv('INVENTORY_REPORT_TEST_MARIADB_ADMIN_PASSWORD'),
    ],
];
$configuredEngines = [];
foreach ($engineConfigs as $label => $config) {
    $environmentPrefix = $label === 'MySQL 8.0' ? 'INVENTORY_REPORT_TEST_MYSQL' : 'INVENTORY_REPORT_TEST_MARIADB';
    $present = 0;
    foreach (['dsn', 'user', 'password'] as $key) {
        $value = $config[$key];
        if ($value !== false && $value !== '') {
            $present++;
        }
    }
    if ($present === 0) {
        fwrite(STDOUT, "SKIP: {$label} RPT-045 engine check needs {$environmentPrefix}_ADMIN_DSN/USER/PASSWORD and INVENTORY_REPORT_TEST_ALLOW_SCHEMA_CREATE=1.\n");
    } elseif ($present !== 3) {
        fwrite(STDERR, "FAIL: {$label} has a partially configured disposable admin connection.\n");
        exit(1);
    } else {
        $configuredEngines[$label] = $config;
    }
}
if (!empty($configuredEngines) && getenv('INVENTORY_REPORT_TEST_ALLOW_SCHEMA_CREATE') !== '1') {
    fwrite(STDERR, "FAIL: Set INVENTORY_REPORT_TEST_ALLOW_SCHEMA_CREATE=1 for throwaway engine schemas.\n");
    exit(1);
}

$engineFailures = [];
foreach ($configuredEngines as $label => $config) {
    $admin = null;
    $appDb = null;
    $schemaCreated = false;
    $schema = 'rpt045_' . bin2hex(random_bytes(6));
    try {
        inventoryReportEngineAssert(preg_match('/(?:^|[;:])dbname=/i', (string)$config['dsn']) !== 1, $label . ' admin DSN must omit dbname.');
        $admin = inventoryReportEngineConnection((string)$config['dsn'], (string)$config['user'], (string)$config['password']);
        $version = (string)$admin->createCommand('SELECT VERSION()')->queryScalar();
        $isMariaDb = stripos($version, 'MariaDB') !== false;
        $expectedVersion = $label === 'MySQL 8.0' ? 'MySQL 8.0.x' : 'MariaDB 10.3.39';
        $versionMatches = $label === 'MySQL 8.0'
            ? preg_match('/^8\.0\.\d+(?:[^0-9]|$)/', $version) === 1 && !$isMariaDb
            : preg_match('/^10\.3\.39(?:[^0-9]|$)/', $version) === 1 && $isMariaDb;
        if (!$versionMatches) {
            fwrite(STDOUT, "SKIP: {$label} RPT-045 engine check requires {$expectedVersion}; connected server reports {$version}.\n");
            continue;
        }
        $admin->createCommand('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')->execute();
        $schemaCreated = true;
        $appDb = inventoryReportEngineConnection(rtrim((string)$config['dsn'], ';') . ';dbname=' . $schema, (string)$config['user'], (string)$config['password']);
        $appDb->createCommand(inventoryReportTemplatesSchemaSql())->execute();

        $edited = [
            'slug' => 'collection-size', 'name' => 'Owner edited title', 'description' => 'Edited description',
            'help_text' => 'Edited help', 'category' => 'other', 'sql_template' => 'SELECT 123', 'parameters' => '[]',
            'data_source' => 'folio', 'default_limit' => 17, 'is_active' => 0, 'created_by' => 'ai',
            'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-02-03 04:05:06',
        ];
        $appDb->createCommand()->insert('report_templates', $edited)->execute();
        $existingBefore = $appDb->createCommand('SELECT * FROM report_templates WHERE slug = :slug', [':slug' => 'collection-size'])->queryOne();
        $file = ['filename' => '077_collection_size_report.sql', 'path' => $migrationPath];
        app\services\MigrationService::executeMigrationFile($appDb, $file);
        app\services\MigrationService::executeMigrationFile($appDb, $file);
        $existingAfter = $appDb->createCommand('SELECT * FROM report_templates WHERE slug = :slug', [':slug' => 'collection-size'])->queryOne();
        inventoryReportEngineAssert($existingAfter === $existingBefore, $label . ' preserves edited inactive report values and updated_at across two runs.');
        inventoryReportEngineAssert(app\services\InventoryReportMigrationRecognitionService::migrationAppearsApplied($appDb, '077_collection_size_report.sql'), $label . ' recognizes the existing slug regardless of its edited contents.');

        $appDb->createCommand('DELETE FROM report_templates WHERE slug = :slug', [':slug' => 'collection-size'])->execute();
        app\services\MigrationService::executeMigrationFile($appDb, $file);
        $insertedFirst = $appDb->createCommand('SELECT * FROM report_templates WHERE slug = :slug', [':slug' => 'collection-size'])->queryOne();
        inventoryReportEngineAssert(is_array($insertedFirst), $label . ' inserted the canonical report row.');
        foreach (['name', 'description', 'help_text', 'sql_template'] as $field) {
            inventoryReportEngineAssert($insertedFirst[$field] === $definition[$field], $label . ' stores the canonical ' . $field . ' value from migration 077.');
        }
        $storedParameters = is_string($insertedFirst['parameters'])
            ? json_decode($insertedFirst['parameters'], true)
            : $insertedFirst['parameters'];
        inventoryReportEngineAssert(
            inventoryReportNormalizeJsonValue($storedParameters)
                === inventoryReportNormalizeJsonValue(json_decode($definition['parameters'], true)),
            $label . ' stores the canonical decoded parameters from migration 077.'
        );
        app\services\MigrationService::executeMigrationFile($appDb, $file);
        $insertedSecond = $appDb->createCommand('SELECT * FROM report_templates WHERE slug = :slug', [':slug' => 'collection-size'])->queryOne();
        inventoryReportEngineAssert(is_array($insertedFirst) && $insertedFirst === $insertedSecond, $label . ' inserts the canonical report once and leaves its second-run row unchanged.');
        inventoryReportEngineAssert((int)$insertedFirst['default_limit'] === 10000 && (int)$insertedFirst['is_active'] === 1, $label . ' inserts the expected report cap and active state.');
        fwrite(STDOUT, "PASS: RPT-045 {$label} ({$version}) guarded insert and idempotence\n");
    } catch (Throwable $exception) {
        $engineFailures[] = $label . ': ' . $exception->getMessage();
    } finally {
        if ($appDb !== null) {
            $appDb->close();
        }
        if ($schemaCreated && $admin !== null) {
            try {
                $admin->createCommand('DROP DATABASE `' . $schema . '`')->execute();
            } catch (Throwable $cleanupError) {
                $engineFailures[] = $label . ' cleanup: ' . $cleanupError->getMessage();
            }
        }
        if ($admin !== null) {
            $admin->close();
        }
    }
}
if (!empty($engineFailures)) {
    fwrite(STDERR, "FAIL: " . implode("\nFAIL: ", $engineFailures) . "\n");
    exit(1);
}
