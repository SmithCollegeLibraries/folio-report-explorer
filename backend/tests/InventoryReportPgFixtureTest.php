<?php

// Dedicated throwaway PostgreSQL fixture only; never reads FOLIO_PG_* settings.
// Set INVENTORY_PG_FIXTURE_DSN, INVENTORY_PG_FIXTURE_USER, INVENTORY_PG_FIXTURE_PASS,
// and INVENTORY_PG_FIXTURE_ALLOW_RESET=1. Without them this file prints SKIP;
// with them it replaces schema inventory on the dedicated throwaway database.
$dsn = getenv('INVENTORY_PG_FIXTURE_DSN') ?: '';
if ($dsn === '') {
    fwrite(STDOUT, "SKIP: set INVENTORY_PG_FIXTURE_DSN/USER/PASS and INVENTORY_PG_FIXTURE_ALLOW_RESET=1 for the disposable PostgreSQL fixture.\n");
    exit(0);
}
if (getenv('INVENTORY_PG_FIXTURE_ALLOW_RESET') !== '1') {
    fwrite(STDERR, "FAIL: INVENTORY_PG_FIXTURE_ALLOW_RESET=1 is required because the fixture recreates schema inventory.\n");
    exit(1);
}
if (strpos($dsn, 'pgsql:') !== 0) {
    fwrite(STDERR, "FAIL: INVENTORY_PG_FIXTURE_DSN must be a dedicated PDO PostgreSQL DSN.\n");
    exit(1);
}
if (!extension_loaded('pdo_pgsql')) {
    fwrite(STDERR, "FAIL: PDO PostgreSQL is required when INVENTORY_PG_FIXTURE_DSN is configured.\n");
    exit(1);
}

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/MigrationService.php';
require_once __DIR__ . '/../services/LdpSqlPolicyService.php';
require_once __DIR__ . '/../models/ReportTemplate.php';
require_once __DIR__ . '/../models/QueryJob.php';
require_once __DIR__ . '/../commands/ExportWorkerController.php';
require_once __DIR__ . '/support/InventoryReportMigrationDefinition.php';

function inventoryPgFixtureFail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function inventoryPgFixtureAssert(bool $condition, string $message): void
{
    if (!$condition) {
        inventoryPgFixtureFail($message);
    }
}

function inventoryPgFixtureSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        inventoryPgFixtureFail($message
            . "\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true));
    }
}

function inventoryPgFixtureRows(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_NUM);
}

function inventoryPgFixtureMeasures(array $row): array
{
    $measures = [];
    foreach (['Titles', 'Holdings', 'Items', 'Items per title'] as $column) {
        $measures[] = $row[$column] === null ? null : (string)$row[$column];
    }
    return $measures;
}

function inventoryPgFixtureReportResult(PDO $pdo, app\models\ReportTemplate $report, array $inputs, ?string $sqlOverride = null): array
{
    $bound = $report->bindParams($inputs, $sqlOverride);
    app\services\LdpSqlPolicyService::validate($bound['sql']);
    $statement = $pdo->prepare($bound['sql']);
    $statement->execute($bound['params']);
    $columns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $columns[] = $statement->getColumnMeta($index)['name'];
    }
    return ['columns' => $columns, 'rows' => $statement->fetchAll(PDO::FETCH_ASSOC), 'sql' => $bound['sql'], 'params' => $bound['params']];
}

class InventoryPgReportTemplate extends app\models\ReportTemplate
{
    public $sql_template;
    public $parameters;
    public $default_limit;
}

class InventoryPgQueryJob extends app\models\QueryJob
{
    public $metadata;
    public $sql_text;

    public function getDecodedMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }
}

function inventoryPgFixtureExportSql(string $sql): string
{
    $worker = (new ReflectionClass(app\commands\ExportWorkerController::class))->newInstanceWithoutConstructor();
    $job = new InventoryPgQueryJob();
    $job->metadata = null;
    $job->sql_text = $sql;
    $method = new ReflectionMethod($worker, 'prepareExportSql');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($worker, $job, 6);
}

try {
    $pdo = new PDO($dsn, getenv('INVENTORY_PG_FIXTURE_USER') ?: '', getenv('INVENTORY_PG_FIXTURE_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $exception) {
    inventoryPgFixtureFail('Could not connect to the explicitly configured disposable PostgreSQL database: ' . $exception->getMessage());
}

$fixturePath = __DIR__ . '/support/inventory_reports_pg.sql';
$fixtureSql = file_get_contents($fixturePath);
inventoryPgFixtureAssert(is_string($fixtureSql), 'Read the synthetic inventory PostgreSQL fixture.');
foreach (preg_split('/;\s*(?:\r?\n|$)/', trim($fixtureSql)) as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec(trim($statement));
    }
}

$migrationPath = __DIR__ . '/../../mysql/migrations/077_collection_size_report.sql';
$definition = inventoryReportLoadDefinition($migrationPath);
$parameters = json_decode($definition['parameters'], true);
$options = [];
foreach ($parameters as $parameter) {
    if (($parameter['type'] ?? null) === 'select') {
        app\services\LdpSqlPolicyService::validate($parameter['options_sql']);
        $options[$parameter['name']] = inventoryPgFixtureRows($pdo, $parameter['options_sql']);
    }
}
$collegeSmith = '10000000-0000-4000-8000-000000000001';
$collegeFive = '10000000-0000-4000-8000-000000000002';
$collegeEmpty = '10000000-0000-4000-8000-000000000003';
$libraryNeilson = '20000000-0000-4000-8000-000000000001';
$libraryEmpty = '20000000-0000-4000-8000-000000000004';
$materialBook = '40000000-0000-4000-8000-000000000001';
$materialEbook = '40000000-0000-4000-8000-000000000002';
$materialDuplicateBook = '40000000-0000-4000-8000-000000000003';
inventoryPgFixtureSame([
    ['', 'Choose a college'], ['__all__', 'All colleges'],
    [$collegeEmpty, 'Empty College'], [$collegeFive, 'Five Colleges'], [$collegeSmith, 'Smith College'],
], $options['college'], 'College options return the required two-column order.');
inventoryPgFixtureSame([
    ['college', 'College'], ['library', 'Library'], ['location', 'Location'],
    ['materialType', 'Material type'], ['library-material-type', 'Library and material type'],
], $options['groupBy'], 'Group-by options return the five fixed choices in order.');
inventoryPgFixtureSame([
    [$libraryEmpty, 'Empty Library'], [$libraryFive = '20000000-0000-4000-8000-000000000003', 'FC · Five Colleges eresources'],
    ['20000000-0000-4000-8000-000000000002', 'SC · Brown Fine Arts Library'], [$libraryNeilson, 'SC · Neilson Library'],
], $options['library'], 'Library options use text ids and joined campus codes.');
inventoryPgFixtureSame([
    [$materialBook, 'Book'], [$materialDuplicateBook, 'Book'], [$materialEbook, 'E-Book'],
], $options['materialType'], 'Material-type options project ids as text and retain same-name records.');
inventoryPgFixtureSame([
    ['Available', 'Available'], ['Checked out', 'Checked out'], ['Missing', 'Missing'], ['Long missing', 'Long missing'],
    ['Aged to lost', 'Aged to lost'], ['Declared lost', 'Declared lost'], ['Lost and paid', 'Lost and paid'],
    ['Claimed returned', 'Claimed returned'], ['In process', 'In process'],
    ['In process (non-requestable)', 'In process (non-requestable)'], ['In transit', 'In transit'],
    ['Awaiting pickup', 'Awaiting pickup'], ['Awaiting delivery', 'Awaiting delivery'], ['Paged', 'Paged'],
    ['On order', 'On order'], ['Order closed', 'Order closed'], ['Restricted', 'Restricted'],
    ['Unavailable', 'Unavailable'], ['Unknown', 'Unknown'], ['Withdrawn', 'Withdrawn'],
    ['Intellectual item', 'Intellectual item'],
], $options['itemStatus'], 'Item-status options are the fixed literal list, not a query over item rows.');
inventoryPgFixtureSame([
    ['no', 'Exclude suppressed items'], ['yes', 'Include suppressed items'],
], $options['includeSuppressed'], 'Suppression options expose the default and include choice.');
foreach ($options as $name => $rows) {
    foreach ($rows as $row) {
        inventoryPgFixtureAssert(count($row) === 2, $name . ' options return exactly value and label.');
    }
}

$report = new InventoryPgReportTemplate();
$report->sql_template = $definition['sql_template'];
$report->parameters = $definition['parameters'];
$report->default_limit = 3;
$smallLimitSql = preg_replace('/LIMIT 10000$/', 'LIMIT 6', $definition['sql_template']);
inventoryPgFixtureAssert(strpos($smallLimitSql, 'LIMIT 6') !== false, 'The fixture uses a small outer row cap.');
$expectedHeaders = ['College', 'Group', 'Material type', 'Titles', 'Holdings', 'Items', 'Items per title'];
$commonInputs = [
    'college' => $collegeSmith, 'groupBy' => 'library', 'library' => '', 'materialType' => '',
    'itemStatus' => '', 'includeSuppressed' => 'no',
];
$modes = [
    'college' => array_merge($commonInputs, ['groupBy' => 'college']),
    'library' => array_merge($commonInputs, ['groupBy' => 'library']),
    'location' => array_merge($commonInputs, ['groupBy' => 'location']),
    'material type' => array_merge($commonInputs, ['groupBy' => 'materialType']),
    'library and material type' => array_merge($commonInputs, ['groupBy' => 'library-material-type']),
];
$modeResults = [];
foreach ($modes as $label => $inputs) {
    $tableResult = inventoryPgFixtureReportResult($pdo, $report, $inputs, $smallLimitSql);
    inventoryPgFixtureSame($expectedHeaders, $tableResult['columns'], $label . ' table SQL returns the seven fixed headers.');
    $exportSql = inventoryPgFixtureExportSql($tableResult['sql']);
    app\services\LdpSqlPolicyService::validate($exportSql);
    inventoryPgFixtureAssert(preg_match('/\nLIMIT 6$/', $exportSql) === 1, $label . ' worker export retains the test row cap.');
    $exportStatement = $pdo->prepare($exportSql);
    $exportStatement->execute($tableResult['params']);
    $exportColumns = [];
    for ($index = 0; $index < $exportStatement->columnCount(); $index++) {
        $exportColumns[] = $exportStatement->getColumnMeta($index)['name'];
    }
    inventoryPgFixtureSame($tableResult['columns'], $exportColumns, $label . ' export SQL returns the same column order.');
    inventoryPgFixtureSame($tableResult['rows'], $exportStatement->fetchAll(PDO::FETCH_ASSOC), $label . ' table and worker export return the same ordered rows.');
    $modeResults[$label] = $tableResult['rows'];
}

$neilsonRows = array_values(array_filter($modeResults['library'], function ($row) { return $row['Group'] === 'Neilson Library'; }));
inventoryPgFixtureSame(1, count($neilsonRows), 'The Smith library grouping returns one Neilson row.');
inventoryPgFixtureSame(['3', '4', '5', '1.67'], inventoryPgFixtureMeasures($neilsonRows[0]), 'Five counted items on four holdings and three instances produce the expected ratio.');
$noTitleRows = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, ['groupBy' => 'location']), $smallLimitSql);
$locationRows = array_values(array_filter($noTitleRows['rows'], function ($row) { return $row['Group'] === 'No-title location'; }));
inventoryPgFixtureSame(1, count($locationRows), 'The no-title item appears in its location group.');
inventoryPgFixtureSame(['0', '1', '1', null], inventoryPgFixtureMeasures($locationRows[0]), 'An item group with no title has zero titles and a NULL ratio.');

$emptyCampus = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => $collegeEmpty, 'groupBy' => 'college',
]), $smallLimitSql);
inventoryPgFixtureSame([], $emptyCampus['rows'], 'A college with no items returns no rows.');
inventoryPgFixtureSame($expectedHeaders, $emptyCampus['columns'], 'An empty table result still exposes report headers.');
$emptyCampusExport = inventoryPgFixtureExportSql($emptyCampus['sql']);
$emptyCampusExportStatement = $pdo->prepare($emptyCampusExport);
$emptyCampusExportStatement->execute($emptyCampus['params']);
$emptyCampusExportColumns = [];
for ($index = 0; $index < $emptyCampusExportStatement->columnCount(); $index++) {
    $emptyCampusExportColumns[] = $emptyCampusExportStatement->getColumnMeta($index)['name'];
}
inventoryPgFixtureSame($expectedHeaders, $emptyCampusExportColumns, 'An empty CSV export still has the seven report headers.');
inventoryPgFixtureSame([], $emptyCampusExportStatement->fetchAll(PDO::FETCH_ASSOC), 'An empty college export returns no data rows.');
$emptyLibrary = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'library', 'library' => $libraryEmpty,
]), $smallLimitSql);
inventoryPgFixtureSame([], $emptyLibrary['rows'], 'A library with no items returns no rows.');

$allLocations = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'location',
]), $smallLimitSql);
$unprefixedLocation = array_values(array_filter($allLocations['rows'], function ($row) {
    return $row['Group'] === 'Dict. of Literary Biography';
}));
inventoryPgFixtureSame(1, count($unprefixedLocation), 'The unprefixed location appears in the Location grouping.');
inventoryPgFixtureSame('Five Colleges', $unprefixedLocation[0]['College'], 'An unprefixed location is counted under its joined campus.');

$allLibraries = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'library',
]), $smallLimitSql);
$fiveCollegeLibrary = array_values(array_filter($allLibraries['rows'], function ($row) {
    return $row['College'] === 'Five Colleges' && $row['Group'] === 'Five Colleges eresources';
}));
$smithLibrary = array_values(array_filter($allLibraries['rows'], function ($row) {
    return $row['College'] === 'Smith College' && $row['Group'] === 'Neilson Library';
}));
inventoryPgFixtureSame(['1', '1', '1', '1.00'], inventoryPgFixtureMeasures($fiveCollegeLibrary[0]), 'A shared title counts once in the other campus library.');
inventoryPgFixtureSame(['3', '4', '5', '1.67'], inventoryPgFixtureMeasures($smithLibrary[0]), 'The shared title counts once in Smith while its other titles and holdings stay in that library row.');

$includeSuppressed = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'includeSuppressed' => 'yes',
]), $smallLimitSql);
$includedNeilson = array_values(array_filter($includeSuppressed['rows'], function ($row) { return $row['Group'] === 'Neilson Library'; }));
inventoryPgFixtureSame(['3', '4', '6', '2.00'], inventoryPgFixtureMeasures($includedNeilson[0]), 'Include suppressed adds the true item; false and NULL remain counted by the default.');

$available = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'itemStatus' => 'Available',
]), $smallLimitSql);
$availableNeilson = array_values(array_filter($available['rows'], function ($row) { return $row['Group'] === 'Neilson Library'; }));
inventoryPgFixtureSame(['2', '2', '2', '1.00'], inventoryPgFixtureMeasures($availableNeilson[0]), 'Exact status filtering excludes NULL statuses and leaves other groups unaffected.');

$libraryType = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'library-material-type',
]), $smallLimitSql);
$neilsonTypes = array_values(array_filter($libraryType['rows'], function ($row) {
    return $row['College'] === 'Smith College' && $row['Group'] === 'Neilson Library';
}));
inventoryPgFixtureSame(3, count($neilsonTypes), 'Combined grouping keeps material types separate inside one library.');
inventoryPgFixtureSame(['Book', 'E-Book', '(none)'], array_column($neilsonTypes, 'Material type'), 'Combined grouping sorts named material types before the NULL material type row.');
$fiveCollegeLibraryType = array_values(array_filter($libraryType['rows'], function ($row) {
    return $row['Group'] === 'Five Colleges eresources';
}));
inventoryPgFixtureSame(1, count($fiveCollegeLibraryType), 'The unprefixed location library appears in the combined grouping.');
inventoryPgFixtureSame('Five Colleges', $fiveCollegeLibraryType[0]['College'], 'The unprefixed location library is grouped under its joined campus.');

$allMaterialTypes = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'materialType',
]), $smallLimitSql);
$allBookRows = array_values(array_filter($allMaterialTypes['rows'], function ($row) { return $row['Group'] === 'Book'; }));
inventoryPgFixtureSame(2, count($allBookRows), 'Same display names from different material-type ids remain separate groups.');
inventoryPgFixtureSame(['2', '3', '4', '2.00'], inventoryPgFixtureMeasures($allBookRows[0]), 'All colleges count the shared instance once for the same material type.');
inventoryPgFixtureSame('All colleges', $allBookRows[0]['College'], 'All-college material grouping uses the requested College label.');

$smithBook = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'groupBy' => 'materialType', 'materialType' => $materialBook,
]), $smallLimitSql);
inventoryPgFixtureSame(1, count(array_filter($smithBook['rows'], function ($row) { return $row['Group'] === 'Book'; })), 'Exact material-type filtering separates records with the same label.');
inventoryPgFixtureSame(['2', '2', '3', '1.50'], inventoryPgFixtureMeasures($smithBook['rows'][0]), 'The Smith college filter keeps the shared title distinct from other material-type ids.');
$fiveBook = inventoryPgFixtureReportResult($pdo, $report, array_merge($commonInputs, [
    'college' => $collegeFive, 'groupBy' => 'materialType', 'materialType' => $materialBook,
]), $smallLimitSql);
inventoryPgFixtureSame(['1', '1', '1', '1.00'], inventoryPgFixtureMeasures($fiveBook['rows'][0]), 'A college-specific run counts the shared instance separately within that college.');

fwrite(STDOUT, "PASS: RPT-045 synthetic PostgreSQL options, grouping, measures and export fixture\n");
