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

function inventoryPgFixtureOutputRows(array $rows): array
{
    $output = [];
    foreach ($rows as $row) {
        $output[] = [
            $row['College'], $row['Group'], $row['Material type'],
            (string)$row['Titles'], (string)$row['Holdings'], (string)$row['Items'],
            $row['Items per title'] === null ? null : (string)$row['Items per title'],
        ];
    }
    return $output;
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

function inventoryPgFixtureAssertReportRows(
    PDO $pdo,
    app\models\ReportTemplate $report,
    array $inputs,
    array $expectedRows,
    array $expectedHeaders,
    int $genericMaxRows,
    ?string $sqlOverride = null
): array {
    $table = inventoryPgFixtureReportResult($pdo, $report, $inputs, $sqlOverride);
    inventoryPgFixtureSame($expectedHeaders, $table['columns'], 'The table result has the seven fixed headers.');
    inventoryPgFixtureSame($expectedRows, inventoryPgFixtureOutputRows($table['rows']), 'The table returns the complete expected ordered rows.');

    $exportSql = inventoryPgFixtureExportSql($table['sql'], $genericMaxRows);
    app\services\LdpSqlPolicyService::validate($exportSql);
    $limit = preg_match('/\nLIMIT (\d+)$/', $table['sql'], $limitMatch) === 1
        ? min((int)$limitMatch[1], $genericMaxRows)
        : $genericMaxRows;
    inventoryPgFixtureAssert(preg_match('/\nLIMIT ' . $limit . '$/', $exportSql) === 1, 'The worker export applies the expected row cap.');
    $statement = $pdo->prepare($exportSql);
    $statement->execute($table['params']);
    $columns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $columns[] = $statement->getColumnMeta($index)['name'];
    }
    inventoryPgFixtureSame($expectedHeaders, $columns, 'The worker export has the seven fixed headers.');
    inventoryPgFixtureSame($expectedRows, inventoryPgFixtureOutputRows($statement->fetchAll(PDO::FETCH_ASSOC)), 'The worker export returns the complete expected ordered rows.');
    return $table;
}

class InventoryPgReportTemplate extends app\models\ReportTemplate
{
    public $sql_template;
    public $parameters;
    public $default_limit = 10000;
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

function inventoryPgFixtureExportSql(string $sql, int $genericMaxRows): string
{
    $worker = (new ReflectionClass(app\commands\ExportWorkerController::class))->newInstanceWithoutConstructor();
    $job = new InventoryPgQueryJob();
    $job->metadata = null;
    $job->sql_text = $sql;
    $method = new ReflectionMethod($worker, 'prepareExportSql');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($worker, $job, $genericMaxRows);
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
$collegeMissingA = '10000000-0000-4000-8000-000000000004';
$libraryNeilson = '20000000-0000-4000-8000-000000000001';
$libraryEmpty = '20000000-0000-4000-8000-000000000004';
$libraryMissingA = '20000000-0000-4000-8000-000000000007';
$librarySharedSmith = '20000000-0000-4000-8000-000000000005';
$librarySharedFive = '20000000-0000-4000-8000-000000000006';
$materialBook = '40000000-0000-4000-8000-000000000001';
$materialEbook = '40000000-0000-4000-8000-000000000002';
$materialDuplicateBook = '40000000-0000-4000-8000-000000000003';
$materialMissingA = '40000000-0000-4000-8000-000000000004';
$materialMissingB = '40000000-0000-4000-8000-000000000005';
inventoryPgFixtureSame([
    ['', 'Choose a college'], ['__all__', 'All colleges'],
    [$collegeEmpty, 'Empty College'], [$collegeFive, 'Five Colleges'], [$collegeSmith, 'Smith College'],
], $options['college'], 'College options return the required two-column order.');
inventoryPgFixtureSame([
    ['college', 'College'], ['library', 'Library'], ['location', 'Location'],
    ['materialType', 'Material type'], ['library-material-type', 'Library and material type'],
], $options['groupBy'], 'Group-by options return the five fixed choices in order.');
inventoryPgFixtureSame([
    ['20000000-0000-4000-8000-000000000003', 'FC · Five Colleges eresources'],
    [$librarySharedFive, 'FC · Shared Library'],
    ['20000000-0000-4000-8000-000000000002', 'SC · Brown Fine Arts Library'],
    [$libraryNeilson, 'SC · Neilson Library'],
    [$librarySharedSmith, 'SC · Shared Library'],
    [$libraryEmpty, 'ZZ · Empty Library'],
], $options['library'], 'Library options use each library own campus, including same-named libraries without locations.');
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
$genericMaxRows = 500000;
$expectedHeaders = ['College', 'Group', 'Material type', 'Titles', 'Holdings', 'Items', 'Items per title'];
$commonInputs = [
    'college' => '__all__', 'groupBy' => 'library', 'library' => '', 'materialType' => '',
    'itemStatus' => '', 'includeSuppressed' => 'no',
];
$modes = [
    'college' => array_merge($commonInputs, ['groupBy' => 'college']),
    'library' => array_merge($commonInputs, ['groupBy' => 'library']),
    'location' => array_merge($commonInputs, ['groupBy' => 'location']),
    'material type' => array_merge($commonInputs, ['groupBy' => 'materialType']),
    'library and material type' => array_merge($commonInputs, ['groupBy' => 'library-material-type']),
];
// The fixture's named values sort the same under C and en_US; missing lookup names use NULLS LAST.
$expectedModes = [
    'college' => [
        ['Five Colleges', 'Five Colleges', '', '1', '1', '1', '1.00'],
        ['Smith College', 'Smith College', '', '6', '8', '13', '2.17'],
        ['(none)', '(none)', '', '1', '1', '1', '1.00'],
        ['(none)', '(none)', '', '1', '1', '1', '1.00'],
        ['(none)', '(none)', '', '2', '2', '2', '1.00'],
    ],
    'library' => [
        ['Five Colleges', 'Five Colleges eresources', '', '1', '1', '1', '1.00'],
        ['Smith College', 'Brown Fine Arts Library', '', '1', '1', '3', '3.00'],
        ['Smith College', 'Neilson Library', '', '3', '4', '5', '1.67'],
        ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
        ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
        ['Smith College', '(none)', '', '0', '1', '3', null],
        ['(none)', 'Brown Fine Arts Library', '', '1', '1', '1', '1.00'],
        ['(none)', 'Brown Fine Arts Library', '', '1', '1', '1', '1.00'],
        ['(none)', '(none)', '', '2', '2', '2', '1.00'],
    ],
    'location' => [
        ['Five Colleges', 'Dict. of Literary Biography', '', '1', '1', '1', '1.00'],
        ['Smith College', 'Brown Fine Arts', '', '1', '1', '3', '3.00'],
        ['Smith College', 'Missing library A location', '', '1', '1', '1', '1.00'],
        ['Smith College', 'Missing library B location', '', '1', '1', '1', '1.00'],
        ['Smith College', 'Neilson', '', '3', '4', '5', '1.67'],
        ['Smith College', 'No-title location', '', '0', '1', '3', null],
        ['(none)', 'Missing campus A location', '', '1', '1', '1', '1.00'],
        ['(none)', 'Missing campus B location', '', '1', '1', '1', '1.00'],
        ['(none)', '(none)', '', '1', '1', '1', '1.00'],
        ['(none)', '(none)', '', '1', '1', '1', '1.00'],
    ],
    'material type' => [
        ['All colleges', 'Book', '', '8', '9', '10', '1.25'],
        ['All colleges', 'Book', '', '1', '1', '1', '1.00'],
        ['All colleges', 'E-Book', '', '1', '1', '1', '1.00'],
        ['All colleges', '(none)', '', '1', '1', '1', '1.00'],
        ['All colleges', '(none)', '', '1', '1', '1', '1.00'],
        ['All colleges', '(none)', '', '1', '2', '4', '4.00'],
    ],
    'library and material type' => [
        ['Five Colleges', 'Five Colleges eresources', 'Book', '1', '1', '1', '1.00'],
        ['Smith College', 'Brown Fine Arts Library', 'Book', '1', '1', '1', '1.00'],
        ['Smith College', 'Brown Fine Arts Library', '(none)', '1', '1', '1', '1.00'],
        ['Smith College', 'Brown Fine Arts Library', '(none)', '1', '1', '1', '1.00'],
        ['Smith College', 'Neilson Library', 'Book', '2', '2', '3', '1.50'],
        ['Smith College', 'Neilson Library', 'E-Book', '1', '1', '1', '1.00'],
        ['Smith College', 'Neilson Library', '(none)', '1', '1', '1', '1.00'],
        ['Smith College', '(none)', 'Book', '1', '1', '1', '1.00'],
        ['Smith College', '(none)', 'Book', '1', '1', '1', '1.00'],
        ['Smith College', '(none)', '(none)', '0', '1', '3', null],
        ['(none)', 'Brown Fine Arts Library', 'Book', '1', '1', '1', '1.00'],
        ['(none)', 'Brown Fine Arts Library', 'Book', '1', '1', '1', '1.00'],
        ['(none)', '(none)', 'Book', '2', '2', '2', '1.00'],
    ],
];
foreach ($modes as $label => $inputs) {
    inventoryPgFixtureAssertReportRows(
        $pdo, $report, $inputs, $expectedModes[$label], $expectedHeaders, $genericMaxRows
    );
}

$neilsonFilteredInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'library', 'library' => $libraryNeilson,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $neilsonFilteredInputs, [
    ['Smith College', 'Neilson Library', '', '3', '4', '5', '1.67'],
], $expectedHeaders, $genericMaxRows);

$availableInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'library', 'itemStatus' => 'Available',
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $availableInputs, [
    ['Smith College', 'Brown Fine Arts Library', '', '1', '1', '1', '1.00'],
    ['Smith College', 'Neilson Library', '', '2', '2', '2', '1.00'],
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
], $expectedHeaders, $genericMaxRows);

$includeSuppressedInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'library', 'includeSuppressed' => 'yes',
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $includeSuppressedInputs, [
    ['Smith College', 'Brown Fine Arts Library', '', '1', '1', '3', '3.00'],
    ['Smith College', 'Neilson Library', '', '3', '4', '6', '2.00'],
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
    ['Smith College', '(none)', '', '0', '1', '3', null],
], $expectedHeaders, $genericMaxRows);

$smithBookInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'materialType', 'materialType' => $materialBook,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $smithBookInputs, [
    ['Smith College', 'Book', '', '4', '4', '5', '1.25'],
], $expectedHeaders, $genericMaxRows);

$fiveBookInputs = array_merge($commonInputs, [
    'college' => $collegeFive, 'groupBy' => 'materialType', 'materialType' => $materialBook,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $fiveBookInputs, [
    ['Five Colleges', 'Book', '', '1', '1', '1', '1.00'],
], $expectedHeaders, $genericMaxRows);

$missingTypeInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'materialType', 'materialType' => $materialMissingA,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $missingTypeInputs, [
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
], $expectedHeaders, $genericMaxRows);
$missingTypeBInputs = array_merge($commonInputs, [
    'college' => $collegeSmith, 'groupBy' => 'materialType', 'materialType' => $materialMissingB,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $missingTypeBInputs, [
    ['Smith College', '(none)', '', '1', '1', '1', '1.00'],
], $expectedHeaders, $genericMaxRows);

$emptyCampusInputs = array_merge($commonInputs, [
    'college' => $collegeEmpty, 'groupBy' => 'college',
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $emptyCampusInputs, [], $expectedHeaders, $genericMaxRows);
$emptyLibraryInputs = array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'library', 'library' => $libraryEmpty,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $emptyLibraryInputs, [], $expectedHeaders, $genericMaxRows);
$missingCollegeInputs = array_merge($commonInputs, [
    'college' => $collegeMissingA, 'groupBy' => 'college',
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $missingCollegeInputs, [], $expectedHeaders, $genericMaxRows);
$missingLibraryInputs = array_merge($commonInputs, [
    'college' => '__all__', 'groupBy' => 'library', 'library' => $libraryMissingA,
]);
inventoryPgFixtureAssertReportRows($pdo, $report, $missingLibraryInputs, [], $expectedHeaders, $genericMaxRows);

$truncatingSql = preg_replace('/LIMIT 10000$/', 'LIMIT 2', $definition['sql_template']);
$expectedTruncatedRows = array_slice($expectedModes['library and material type'], 0, 2);
inventoryPgFixtureSame(2, count($expectedTruncatedRows), 'The literal combined-group expectations contain two cap rows.');
inventoryPgFixtureAssert(count($expectedModes['library and material type']) > 2, 'The combined grouping fixture has more rows than the truncating cap.');
$truncatedResult = inventoryPgFixtureAssertReportRows(
    $pdo,
    $report,
    $modes['library and material type'],
    $expectedTruncatedRows,
    $expectedHeaders,
    $genericMaxRows,
    $truncatingSql
);
inventoryPgFixtureAssert(preg_match('/\nLIMIT 2$/', $truncatedResult['sql']) === 1, 'The table query retains the genuinely truncating LIMIT 2.');

fwrite(STDOUT, "PASS: RPT-045 synthetic PostgreSQL exact ordered rows, options, grouping, measures and export cap\n");
