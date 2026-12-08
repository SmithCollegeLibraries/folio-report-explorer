<?php

// Dedicated throwaway PostgreSQL fixture only; never reads FOLIO_PG_* settings.
// Set INVENTORY_PG_FIXTURE_DSN, INVENTORY_PG_FIXTURE_USER, INVENTORY_PG_FIXTURE_PASS,
// and INVENTORY_PG_FIXTURE_ALLOW_RESET=1. Without them this file prints SKIP;
// with them it replaces schema inventory on that disposable database. Run on
// PostgreSQL 16 with C and en_US database collations.
$dsn = getenv('INVENTORY_PG_FIXTURE_DSN') ?: '';
if ($dsn === '') {
    fwrite(STDOUT, "SKIP: set INVENTORY_PG_FIXTURE_DSN/USER/PASS and INVENTORY_PG_FIXTURE_ALLOW_RESET=1 for the disposable PostgreSQL 16 RPT-046 fixture (C and en_US collations).\n");
    exit(0);
}
if (getenv('INVENTORY_PG_FIXTURE_ALLOW_RESET') !== '1') {
    fwrite(STDERR, "FAIL: INVENTORY_PG_FIXTURE_ALLOW_RESET=1 is required because the RPT-046 fixture recreates schema inventory.\n");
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

function itemStatusFixtureFail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function itemStatusFixtureAssert(bool $condition, string $message): void
{
    if (!$condition) {
        itemStatusFixtureFail($message);
    }
}

function itemStatusFixtureSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        itemStatusFixtureFail($message
            . "\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true));
    }
}

function itemStatusFixtureNormalizeRows(array $rows): array
{
    foreach ($rows as $rowIndex => $row) {
        foreach ($row as $columnIndex => $value) {
            if (is_int($value) || is_float($value)) {
                $rows[$rowIndex][$columnIndex] = (string)$value;
            }
        }
    }
    return $rows;
}

class ItemStatusFixtureReportTemplate extends app\models\ReportTemplate
{
    public $sql_template;
    public $parameters;
    public $default_limit = 10000;
}

class ItemStatusFixtureQueryJob extends app\models\QueryJob
{
    public $metadata;
    public $sql_text;

    public function getDecodedMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }
}

function itemStatusFixtureTemplate(array $definition): ItemStatusFixtureReportTemplate
{
    $report = new ItemStatusFixtureReportTemplate();
    $report->sql_template = $definition['sql_template'];
    $report->parameters = $definition['parameters'];
    $report->default_limit = $definition['default_limit'];
    return $report;
}

function itemStatusFixtureRun(PDO $pdo, app\models\ReportTemplate $report, array $inputs, ?string $sqlOverride = null): array
{
    $bound = $report->bindParams($inputs, $sqlOverride);
    app\services\LdpSqlPolicyService::validate($bound['sql']);
    $statement = $pdo->prepare($bound['sql']);
    $statement->execute($bound['params']);
    $columns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $columns[] = $statement->getColumnMeta($index)['name'];
    }
    return ['columns' => $columns, 'rows' => itemStatusFixtureNormalizeRows($statement->fetchAll(PDO::FETCH_NUM)), 'sql' => $bound['sql'], 'params' => $bound['params']];
}

function itemStatusFixtureExportSql(string $sql, int $limit): string
{
    $worker = (new ReflectionClass(app\commands\ExportWorkerController::class))->newInstanceWithoutConstructor();
    $job = new ItemStatusFixtureQueryJob();
    $job->metadata = null;
    $job->sql_text = $sql;
    $method = new ReflectionMethod($worker, 'prepareExportSql');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($worker, $job, $limit);
}

function itemStatusFixtureAssertReport(
    PDO $pdo,
    app\models\ReportTemplate $report,
    array $inputs,
    array $expectedColumns,
    array $expectedRows,
    ?string $sqlOverride = null
): array {
    $table = itemStatusFixtureRun($pdo, $report, $inputs, $sqlOverride);
    itemStatusFixtureSame($expectedColumns, $table['columns'], 'The report table has the expected column names and order.');
    itemStatusFixtureSame($expectedRows, $table['rows'], 'The report table returns the exact expected ordered rows.');

    $exportSql = itemStatusFixtureExportSql($table['sql'], 500000);
    app\services\LdpSqlPolicyService::validate($exportSql);
    itemStatusFixtureAssert(preg_match('/\nLIMIT (\d+)$/', $exportSql) === 1, 'The worker export retains a numeric report cap.');
    $statement = $pdo->prepare($exportSql);
    $statement->execute($table['params']);
    $exportColumns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $exportColumns[] = $statement->getColumnMeta($index)['name'];
    }
    itemStatusFixtureSame($expectedColumns, $exportColumns, 'The worker export has the same columns and order.');
    itemStatusFixtureSame($expectedRows, itemStatusFixtureNormalizeRows($statement->fetchAll(PDO::FETCH_NUM)), 'The worker export returns the same exact ordered rows.');
    return $table;
}

function itemStatusFixtureOptions(PDO $pdo, array $parameters): array
{
    $options = [];
    foreach ($parameters as $parameter) {
        if (($parameter['type'] ?? null) !== 'select') {
            continue;
        }
        app\services\LdpSqlPolicyService::validate($parameter['options_sql']);
        $statement = $pdo->prepare($parameter['options_sql']);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as $index => $row) {
            itemStatusFixtureSame(2, count($row), $parameter['name'] . ' options return exactly value and label.');
            if ($parameter['name'] === 'college' && $index === 0) {
                itemStatusFixtureSame('', $row[0], 'The required college picker starts with its explicit empty placeholder.');
                itemStatusFixtureSame('Choose a college', $row[1], 'The required college placeholder has its prompt label.');
                continue;
            }
            itemStatusFixtureAssert($row[0] !== null && (string)$row[0] !== '', $parameter['name'] . ' options contain no empty picker value.');
            itemStatusFixtureAssert((string)$row[0] !== '0', $parameter['name'] . ' options contain no value rejected by PHP empty().');
        }
        $options[$parameter['name']] = $rows;
    }
    return $options;
}

try {
    $pdo = new PDO($dsn, getenv('INVENTORY_PG_FIXTURE_USER') ?: '', getenv('INVENTORY_PG_FIXTURE_PASS') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $exception) {
    itemStatusFixtureFail('Could not connect to the explicitly configured disposable PostgreSQL database: ' . $exception->getMessage());
}

$fixturePath = __DIR__ . '/support/item_status_reports_pg.sql';
$fixtureSql = file_get_contents($fixturePath);
itemStatusFixtureAssert(is_string($fixtureSql), 'Read the synthetic RPT-046 PostgreSQL fixture.');
foreach (preg_split('/;\s*(?:\r?\n|$)/', trim($fixtureSql)) as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec(trim($statement));
    }
}

$migrationPath = __DIR__ . '/../../mysql/migrations/078_item_status_reports.sql';
$definitions = inventoryReportLoadDefinitions($migrationPath);
$itemStatusDefinition = $definitions['item-status-by-library'];
$missingLostDefinition = $definitions['missing-and-lost-items'];
$itemStatusParameters = json_decode($itemStatusDefinition['parameters'], true);
$missingLostParameters = json_decode($missingLostDefinition['parameters'], true);
itemStatusFixtureAssert(is_array($itemStatusParameters) && is_array($missingLostParameters), 'Decode the RPT-046 parameter definitions.');

$collegeSmith = '10000000-0000-4000-8000-000000000001';
$collegeFive = '10000000-0000-4000-8000-000000000002';
$collegeStale = '10000000-0000-4000-8000-000000000099';
$librarySmith = '20000000-0000-4000-8000-000000000001';
$libraryFive = '20000000-0000-4000-8000-000000000002';
$libraryStale = '20000000-0000-4000-8000-000000000099';

$itemStatusOptions = itemStatusFixtureOptions($pdo, $itemStatusParameters);
itemStatusFixtureSame([
    ['', 'Choose a college'], ['__all__', 'All colleges'],
    [$collegeFive, 'Five Colleges'], [$collegeSmith, 'Smith College'],
], $itemStatusOptions['college'], 'Item-status college options are ordered placeholder, All colleges, then campuses by name.');
itemStatusFixtureSame([
    ['no', 'Exclude suppressed items'], ['yes', 'Include suppressed items'],
], $itemStatusOptions['includeSuppressed'], 'Item-status suppression choices are ordered and use the default labels.');

$missingLostOptions = itemStatusFixtureOptions($pdo, $missingLostParameters);
itemStatusFixtureSame([
    ['', 'Choose a college'], ['__all__', 'All colleges'],
    [$collegeFive, 'Five Colleges'], [$collegeSmith, 'Smith College'],
], $missingLostOptions['college'], 'Missing and lost college options match the college picker contract.');
itemStatusFixtureSame([
    [$libraryFive, 'FC · Neilson Library'], [$librarySmith, 'SC · Neilson Library'],
    ['20000000-0000-4000-8000-000000000003', 'SC · Neilson Library'],
], $missingLostOptions['library'], 'Library labels include each campus code and omit the id-less lookup row.');
itemStatusFixtureSame([
    ['missing', 'Missing (Missing, Long missing)'],
    ['lost', 'Lost (Aged to lost, Declared lost, Lost and paid)'],
    ['claimed', 'Claimed returned'], ['all', 'All of these'],
], $missingLostOptions['statusGroup'], 'Status group options use the fixed literal order.');
itemStatusFixtureSame([
    ['no', 'Exclude suppressed items'], ['yes', 'Include suppressed items'],
], $missingLostOptions['includeSuppressed'], 'Missing and lost suppression choices match the item-level contract.');

$itemStatusReport = itemStatusFixtureTemplate($itemStatusDefinition);
$missingLostReport = itemStatusFixtureTemplate($missingLostDefinition);
$statusNames = [
    'Available', 'Checked out', 'Missing', 'Long missing', 'Aged to lost', 'Declared lost', 'Lost and paid',
    'Claimed returned', 'In process', 'In process (non-requestable)', 'In transit', 'Awaiting pickup',
    'Awaiting delivery', 'Paged', 'On order', 'Order closed', 'Restricted', 'Unavailable', 'Unknown',
    'Withdrawn', 'Intellectual item', 'Other',
];
$itemStatusColumns = array_merge(['College', 'Library'], $statusNames, ['Total']);
$oneStatusEach = array_merge(array_fill(0, count($statusNames) - 1, '1'), ['0']);
$zeroStatuses = array_fill(0, count($statusNames), '0');
$pivotRows = [
    array_merge(['Five Colleges', 'Neilson Library'], array_replace($zeroStatuses, [2 => '1']), ['1']),
    array_merge(['Smith College', 'Neilson Library'], $oneStatusEach, ['21']),
    array_merge(['Smith College', 'Neilson Library'], array_replace($zeroStatuses, [0 => '1']), ['1']),
    array_merge(['Smith College', '(none)'], array_replace($zeroStatuses, [6 => '1']), ['1']),
    array_merge(['Smith College', '(none)'], array_replace($zeroStatuses, [21 => '2']), ['2']),
    array_merge(['(none)', 'Neilson Library'], array_replace($zeroStatuses, [0 => '1']), ['1']),
];
$itemStatusAllInputs = ['college' => '__all__', 'includeSuppressed' => 'no'];
itemStatusFixtureAssertReport($pdo, $itemStatusReport, $itemStatusAllInputs, $itemStatusColumns, $pivotRows);
$itemStatusSmith = itemStatusFixtureRun($pdo, $itemStatusReport, ['college' => $collegeSmith, 'includeSuppressed' => 'no']);
itemStatusFixtureSame(array_slice($pivotRows, 1, 4), $itemStatusSmith['rows'], 'Smith rows group by campus and library ids, preserving equal library names and missing-library groups.');
foreach ($itemStatusSmith['rows'] as $row) {
    $sum = 0;
    foreach (array_slice($row, 2, count($statusNames)) as $count) {
        $sum += (int)$count;
    }
    itemStatusFixtureSame((int)$row[count($row) - 1], $sum, 'Every pivot Total equals the sum of its status columns.');
}
$itemStatusIncludeSuppressed = array_slice($pivotRows, 1, 4);
$itemStatusIncludeSuppressed[0][4] = '2';
$itemStatusIncludeSuppressed[0][count($itemStatusColumns) - 1] = '22';
itemStatusFixtureAssertReport($pdo, $itemStatusReport, ['college' => $collegeSmith, 'includeSuppressed' => 'yes'], $itemStatusColumns, $itemStatusIncludeSuppressed);
itemStatusFixtureAssertReport($pdo, $itemStatusReport, ['college' => $collegeStale, 'includeSuppressed' => 'no'], $itemStatusColumns, []);

$itemStatusSmallSql = preg_replace('/LIMIT 10000$/', 'LIMIT 2', $itemStatusDefinition['sql_template']);
$smallPivotRows = array_slice($pivotRows, 0, 2);
$smallPivotResult = itemStatusFixtureAssertReport($pdo, $itemStatusReport, $itemStatusAllInputs, $itemStatusColumns, $smallPivotRows, $itemStatusSmallSql);
itemStatusFixtureAssert(preg_match('/\nLIMIT 2$/', $smallPivotResult['sql']) === 1, 'The item-status table and export can enforce a smaller numeric cap.');

$detailColumns = ['Barcode', 'Title', 'Call number', 'Volume/enumeration', 'Library', 'Location', 'Status', 'Status date', 'Material type', 'Item HRID'];
$detailRows = [
    ['BC-003', 'Fixture title 3', 'QA 003', 'v. 1 no. 2', 'Neilson Library', 'Neilson Stacks', 'Missing', '2026-01-13', 'Book', 'it000003'],
    ['BC-004', 'Fixture title 4', 'QA 004', 'v. 2', 'Neilson Library', 'Neilson Stacks', 'Long missing', '2026-01-14', '(none)', 'it000004'],
    ['BC-005', 'Fixture title 5', 'QA 005', 'no. 4', 'Neilson Library', 'Neilson Stacks', 'Aged to lost', '2026-07-13', 'Book', 'it000005'],
    ['BC-006', 'Fixture title 6', 'QA 006', NULL, 'Neilson Library', 'Neilson Stacks', 'Declared lost', '2026-07-14', 'Book', 'it000006'],
    ['BC-007', 'Fixture title 7', 'QA 007', NULL, 'Neilson Library', 'Neilson Stacks', 'Lost and paid', NULL, 'Book', 'it000007'],
    ['BC-008', 'Fixture title 8', 'QA 008', NULL, 'Neilson Library', 'Neilson Stacks', 'Claimed returned', '2026-01-15', 'Book', 'it000008'],
    ['BC-025', 'Fixture title 25', 'QA 025', NULL, '(none)', 'Dangling Library Location', 'Lost and paid', '2026-01-15', 'Book', 'it000025'],
];
$detailByHrid = [];
foreach ($detailRows as $row) {
    $detailByHrid[$row[9]] = $row;
}
$smithDetailInputs = ['college' => $collegeSmith, 'library' => '', 'statusGroup' => 'all', 'statusDateFrom' => '', 'statusDateTo' => '', 'includeSuppressed' => 'no'];
itemStatusFixtureAssertReport($pdo, $missingLostReport, $smithDetailInputs, $detailColumns, $detailRows);
$smallDetailSql = preg_replace('/LIMIT 10000$/', 'LIMIT 2', $missingLostDefinition['sql_template']);
$smallDetailResult = itemStatusFixtureAssertReport($pdo, $missingLostReport, $smithDetailInputs, $detailColumns, array_slice($detailRows, 0, 2), $smallDetailSql);
itemStatusFixtureAssert(preg_match('/\nLIMIT 2$/', $smallDetailResult['sql']) === 1, 'The missing and lost table and export can enforce a smaller numeric cap.');

$groupRows = [
    'missing' => [$detailByHrid['it000003'], $detailByHrid['it000004']],
    'lost' => [$detailByHrid['it000005'], $detailByHrid['it000006'], $detailByHrid['it000007'], $detailByHrid['it000025']],
    'claimed' => [$detailByHrid['it000008']],
];
foreach ($groupRows as $group => $rows) {
    itemStatusFixtureAssertReport($pdo, $missingLostReport, array_merge($smithDetailInputs, ['statusGroup' => $group]), $detailColumns, $rows);
}

$suppressedDetailRow = ['BC-024', 'Fixture title 24', 'QA 024', NULL, 'Neilson Library', 'Neilson Stacks', 'Missing', '2026-01-14', 'Book', 'it000024'];
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusGroup' => 'missing', 'includeSuppressed' => 'yes']),
    $detailColumns,
    array_merge($groupRows['missing'], [$suppressedDetailRow])
);

$fromOnlyRows = [$detailByHrid['it000004'], $detailByHrid['it000005'], $detailByHrid['it000006'], $detailByHrid['it000008'], $detailByHrid['it000025']];
itemStatusFixtureAssertReport($pdo, $missingLostReport, array_merge($smithDetailInputs, ['statusDateFrom' => '2026-01-14']), $detailColumns, $fromOnlyRows);
$toOnlyRows = [$detailByHrid['it000003'], $detailByHrid['it000004']];
itemStatusFixtureAssertReport($pdo, $missingLostReport, array_merge($smithDetailInputs, ['statusDateTo' => '2026-01-14']), $detailColumns, $toOnlyRows);
$bothBoundRows = [$detailByHrid['it000004']];
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusDateFrom' => '2026-01-14', 'statusDateTo' => '2026-01-14']),
    $detailColumns,
    $bothBoundRows
);
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusDateTo' => '2026-01-13']),
    $detailColumns,
    [$detailByHrid['it000003']]
);
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusDateFrom' => '2026-07-14']),
    $detailColumns,
    [$detailByHrid['it000006']]
);
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusDateTo' => '2026-07-13']),
    $detailColumns,
    [$detailByHrid['it000003'], $detailByHrid['it000004'], $detailByHrid['it000005'], $detailByHrid['it000008'], $detailByHrid['it000025']]
);
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($smithDetailInputs, ['statusDateFrom' => '2026-07-13', 'statusDateTo' => '2026-07-13']),
    $detailColumns,
    [$detailByHrid['it000005']]
);
itemStatusFixtureAssertReport($pdo, $missingLostReport, array_merge($smithDetailInputs, ['library' => $librarySmith]), $detailColumns, array_slice($detailRows, 0, 6));
itemStatusFixtureAssertReport($pdo, $missingLostReport, array_merge($smithDetailInputs, ['library' => $libraryStale]), $detailColumns, []);
itemStatusFixtureAssertReport($pdo, $missingLostReport, ['college' => '__all__', 'library' => '', 'statusGroup' => 'all', 'statusDateFrom' => '', 'statusDateTo' => '', 'includeSuppressed' => 'no'], $detailColumns, [
    ['BC-027', 'Fixture title 27', 'QA 027', NULL, 'Neilson Library', 'Five Colleges Stacks', 'Missing', '2026-02-01', '(none)', 'it000027'],
    $detailByHrid['it000003'], $detailByHrid['it000004'], $detailByHrid['it000005'], $detailByHrid['it000006'],
    $detailByHrid['it000007'], $detailByHrid['it000008'], $detailByHrid['it000025'],
]);

$pdo->exec("UPDATE inventory.item__t SET status__name = 'Missing', status__date = '2026-01-16 17:00:00+00'::timestamptz WHERE hrid = 'it000026'");
$danglingCampusRow = ['BC-026', 'Fixture title 26', 'QA 026', NULL, 'Neilson Library', 'Dangling Campus Location', 'Missing', '2026-01-16', 'Book', 'it000026'];
$danglingCampusInputs = [
    'college' => '__all__', 'library' => '', 'statusGroup' => 'missing',
    'statusDateFrom' => '2026-01-16', 'statusDateTo' => '2026-01-16', 'includeSuppressed' => 'no',
];
itemStatusFixtureAssertReport($pdo, $missingLostReport, $danglingCampusInputs, $detailColumns, [$danglingCampusRow]);
itemStatusFixtureAssertReport(
    $pdo,
    $missingLostReport,
    array_merge($danglingCampusInputs, ['college' => $collegeStale]),
    $detailColumns,
    []
);

$pdo->exec("UPDATE inventory.item__t SET effective_shelving_order = CASE hrid
    WHEN 'it000003' THEN 'z'
    WHEN 'it000004' THEN 'a'
    WHEN 'it000005' THEN 'b'
    WHEN 'it000006' THEN 'b'
    WHEN 'it000007' THEN NULL
    WHEN 'it000008' THEN 'y'
    ELSE effective_shelving_order
  END
  WHERE hrid IN ('it000003', 'it000004', 'it000005', 'it000006', 'it000007', 'it000008')");
$orderedDetailRows = [
    $detailByHrid['it000004'], $detailByHrid['it000005'], $detailByHrid['it000006'],
    $detailByHrid['it000008'], $detailByHrid['it000003'], $detailByHrid['it000007'], $detailByHrid['it000025'],
];
itemStatusFixtureAssertReport($pdo, $missingLostReport, $smithDetailInputs, $detailColumns, $orderedDetailRows);
$orderedDetailSql = preg_replace('/LIMIT 10000$/', 'LIMIT 3', $missingLostDefinition['sql_template']);
itemStatusFixtureAssertReport($pdo, $missingLostReport, $smithDetailInputs, $detailColumns, array_slice($orderedDetailRows, 0, 3), $orderedDetailSql);

$insertWeightedStatus = $pdo->prepare('INSERT INTO inventory.item__t (id, effective_location_id, status__name, discovery_suppress) VALUES (CAST(:id AS uuid), CAST(:location AS uuid), :status, false)');
$weightedItemNumber = 1000;
foreach (array_slice($statusNames, 0, count($statusNames) - 1) as $statusIndex => $statusName) {
    for ($copy = 0; $copy < $statusIndex; $copy++) {
        $insertWeightedStatus->execute([
            ':id' => '70000000-0000-4000-8000-' . str_pad((string)$weightedItemNumber, 12, '0', STR_PAD_LEFT),
            ':location' => '30000000-0000-4000-8000-000000000001',
            ':status' => $statusName,
        ]);
        $weightedItemNumber++;
    }
}
$distinctNamedStatusCounts = [];
for ($count = 1; $count <= 21; $count++) {
    $distinctNamedStatusCounts[] = (string)$count;
}
$distinctPivotRows = array_slice($pivotRows, 1, 4);
$distinctPivotRows[0] = array_merge(['Smith College', 'Neilson Library'], $distinctNamedStatusCounts, ['0', '231']);
itemStatusFixtureAssertReport(
    $pdo,
    $itemStatusReport,
    ['college' => $collegeSmith, 'includeSuppressed' => 'no'],
    $itemStatusColumns,
    $distinctPivotRows
);

fwrite(STDOUT, "PASS: RPT-046 synthetic PostgreSQL exact rows, status pivot, filters, Eastern dates, options and export cap\n");
