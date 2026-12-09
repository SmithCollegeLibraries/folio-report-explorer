<?php

// Dedicated throwaway PostgreSQL fixture only; never reads FOLIO_PG_* settings.
// Set INVENTORY_PG_FIXTURE_DSN, INVENTORY_PG_FIXTURE_USER, INVENTORY_PG_FIXTURE_PASS,
// and INVENTORY_PG_FIXTURE_ALLOW_RESET=1. Without them this file prints SKIP;
// with them it replaces schema inventory on that disposable database. Run on
// PostgreSQL 16 with C and en_US database collations, one inventory fixture at a time.
$dsn = getenv('INVENTORY_PG_FIXTURE_DSN') ?: '';
if ($dsn === '') {
    fwrite(STDOUT, "SKIP: set INVENTORY_PG_FIXTURE_DSN/USER/PASS and INVENTORY_PG_FIXTURE_ALLOW_RESET=1 for the disposable PostgreSQL 16 RPT-047 fixture (C and en_US collations).\n");
    exit(0);
}
if (getenv('INVENTORY_PG_FIXTURE_ALLOW_RESET') !== '1') {
    fwrite(STDERR, "FAIL: INVENTORY_PG_FIXTURE_ALLOW_RESET=1 is required because the RPT-047 fixture recreates schema inventory.\n");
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

function locationFixtureFail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function locationFixtureAssert(bool $condition, string $message): void
{
    if (!$condition) {
        locationFixtureFail($message);
    }
}

function locationFixtureSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        locationFixtureFail($message
            . "\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true));
    }
}

function locationFixtureNormalizeRows(array $rows): array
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

class LocationFixtureReportTemplate extends app\models\ReportTemplate
{
    public $sql_template;
    public $parameters;
    public $default_limit = 10000;
}

class LocationFixtureQueryJob extends app\models\QueryJob
{
    public $metadata;
    public $sql_text;

    public function getDecodedMetadata(): array
    {
        return is_array($this->metadata) ? $this->metadata : [];
    }
}

function locationFixtureTemplate(array $definition): LocationFixtureReportTemplate
{
    $report = new LocationFixtureReportTemplate();
    $report->sql_template = $definition['sql_template'];
    $report->parameters = $definition['parameters'];
    $report->default_limit = $definition['default_limit'];
    return $report;
}

function locationFixtureRun(PDO $pdo, app\models\ReportTemplate $report, array $inputs, ?string $sqlOverride = null): array
{
    $bound = $report->bindParams($inputs, $sqlOverride);
    app\services\LdpSqlPolicyService::validate($bound['sql']);
    $statement = $pdo->prepare($bound['sql']);
    $statement->execute($bound['params']);
    $columns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $columns[] = $statement->getColumnMeta($index)['name'];
    }
    return [
        'columns' => $columns,
        'rows' => locationFixtureNormalizeRows($statement->fetchAll(PDO::FETCH_NUM)),
        'sql' => $bound['sql'],
        'params' => $bound['params'],
    ];
}

function locationFixtureExportSql(string $sql, int $limit): string
{
    $worker = (new ReflectionClass(app\commands\ExportWorkerController::class))->newInstanceWithoutConstructor();
    $job = new LocationFixtureQueryJob();
    $job->metadata = null;
    $job->sql_text = $sql;
    $method = new ReflectionMethod($worker, 'prepareExportSql');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($worker, $job, $limit);
}

function locationFixtureAssertReport(
    PDO $pdo,
    app\models\ReportTemplate $report,
    array $inputs,
    array $expectedColumns,
    array $expectedRows,
    ?string $sqlOverride = null
): array {
    $table = locationFixtureRun($pdo, $report, $inputs, $sqlOverride);
    locationFixtureSame($expectedColumns, $table['columns'], 'The report table has the exact expected columns and order.');
    locationFixtureSame($expectedRows, $table['rows'], 'The report table has the exact expected ordered rows.');

    $exportSql = locationFixtureExportSql($table['sql'], 500000);
    app\services\LdpSqlPolicyService::validate($exportSql);
    locationFixtureAssert(preg_match('/\nLIMIT (\d+)$/', $exportSql) === 1, 'The worker export retains a numeric report cap.');
    $statement = $pdo->prepare($exportSql);
    $statement->execute($table['params']);
    $exportColumns = [];
    for ($index = 0; $index < $statement->columnCount(); $index++) {
        $exportColumns[] = $statement->getColumnMeta($index)['name'];
    }
    locationFixtureSame($expectedColumns, $exportColumns, 'The worker export has the same columns and order.');
    locationFixtureSame($expectedRows, locationFixtureNormalizeRows($statement->fetchAll(PDO::FETCH_NUM)), 'The worker export has the exact same ordered rows.');
    return $table;
}

function locationFixtureOptions(PDO $pdo, array $parameters): array
{
    $options = [];
    foreach ($parameters as $parameter) {
        if (($parameter['type'] ?? null) !== 'select') {
            continue;
        }
        locationFixtureAssert(!empty($parameter['options_sql']), $parameter['name'] . ' select has options_sql.');
        app\services\LdpSqlPolicyService::validate($parameter['options_sql']);
        $statement = $pdo->prepare($parameter['options_sql']);
        $statement->execute();
        $rows = $statement->fetchAll(PDO::FETCH_NUM);
        foreach ($rows as $index => $row) {
            locationFixtureSame(2, count($row), $parameter['name'] . ' options return exactly value and label.');
            if (in_array($parameter['name'], ['college', 'location'], true) && $index === 0) {
                locationFixtureSame('', $row[0], $parameter['name'] . ' required options start with an explicit empty placeholder.');
                locationFixtureSame('Choose a ' . $parameter['name'], $row[1], $parameter['name'] . ' placeholder label is exact.');
                continue;
            }
            locationFixtureAssert($row[0] !== null && (string)$row[0] !== '', $parameter['name'] . ' options contain no empty value.');
            locationFixtureAssert((string)$row[0] !== '0', $parameter['name'] . ' options contain no value rejected by PHP empty().');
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
    locationFixtureFail('Could not connect to the explicitly configured disposable PostgreSQL database: ' . $exception->getMessage());
}

$fixturePath = __DIR__ . '/support/location_reports_pg.sql';
$fixtureSql = file_get_contents($fixturePath);
locationFixtureAssert(is_string($fixtureSql), 'Read the synthetic RPT-047 PostgreSQL fixture.');
foreach (preg_split('/;\s*(?:\r?\n|$)/', trim($fixtureSql)) as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec(trim($statement));
    }
}

$migrationPath = __DIR__ . '/../../mysql/migrations/079_location_reports.sql';
$definitions = inventoryReportLoadDefinitions($migrationPath);
locationFixtureSame(['shelf-list-by-location', 'items-in-temporary-location', 'location-directory'], array_keys($definitions), 'Load the three RPT-047 report definitions in migration order.');
$shelfParameters = json_decode($definitions['shelf-list-by-location']['parameters'], true);
$temporaryParameters = json_decode($definitions['items-in-temporary-location']['parameters'], true);
$directoryParameters = json_decode($definitions['location-directory']['parameters'], true);

$collegeSmith = '10000000-0000-4000-8000-000000000001';
$collegeFive = '10000000-0000-4000-8000-000000000002';
$collegeZz = '10000000-0000-4000-8000-000000000003';
$collegeStale = '10000000-0000-4000-8000-000000000099';
$librarySmith = '20000000-0000-4000-8000-000000000001';
$libraryFive = '20000000-0000-4000-8000-000000000002';
$libraryZz = '20000000-0000-4000-8000-000000000003';
$libraryStale = '20000000-0000-4000-8000-000000000099';
$locationSmithAlpha = '30000000-0000-4000-8000-000000000001';
$locationStale = '30000000-0000-4000-8000-000000000009';
$locationStatus = '30000000-0000-4000-8000-000000000006';

$shelfReport = locationFixtureTemplate($definitions['shelf-list-by-location']);
$temporaryReport = locationFixtureTemplate($definitions['items-in-temporary-location']);
$directoryReport = locationFixtureTemplate($definitions['location-directory']);
$shelfOptions = locationFixtureOptions($pdo, $shelfParameters);
locationFixtureSame([
    ['', 'Choose a college'], ['__all__', 'All colleges'],
    [$collegeFive, 'Five Colleges'], [$collegeSmith, 'Smith College'],
    [$collegeZz, 'ZZ Campus'],
], $shelfOptions['college'], 'Shelf List college picker follows placeholder, All colleges, and campus-name order.');
locationFixtureSame([
    ['', 'Choose a location'],
    ['30000000-0000-4000-8000-000000000003', 'FC · Alpha Stacks'],
    ['30000000-0000-4000-8000-000000000008', 'Orphan Shelf'],
    [$locationSmithAlpha, 'SC · Alpha Stacks'],
    ['30000000-0000-4000-8000-000000000002', 'SC · Beta Stacks'],
    ['30000000-0000-4000-8000-000000000004', 'SC · Empty Room'],
    [$locationStatus, 'SC · Statuses'],
    ['30000000-0000-4000-8000-000000000005', 'SC · Suppressed Only'],
    ['30000000-0000-4000-8000-000000000007', 'SC · Unknown State'],
    [$locationStale, 'Stale Lookup'],
    ['30000000-0000-4000-8000-000000000010', 'ZZ · (none)'],
    ['30000000-0000-4000-8000-000000000011', 'ZZ · Zeta Shelf'],
], $shelfOptions['location'], 'Location options include every non-null location id, disambiguate same names, and omit the id-less row.');
$statusNames = [
    'Available', 'Checked out', 'Missing', 'Long missing', 'Aged to lost', 'Declared lost', 'Lost and paid',
    'Claimed returned', 'In process', 'In process (non-requestable)', 'In transit', 'Awaiting pickup',
    'Awaiting delivery', 'Paged', 'On order', 'Order closed', 'Restricted', 'Unavailable', 'Unknown',
    'Withdrawn', 'Intellectual item',
];
$statusOptionRows = [];
foreach ($statusNames as $status) {
    $statusOptionRows[] = [$status, $status];
}
locationFixtureSame($statusOptionRows, $shelfOptions['itemStatus'], 'Shelf List status options are the exact ordered FOLIO status literals.');
locationFixtureSame([
    ['no', 'Exclude suppressed items'], ['yes', 'Include suppressed items'],
], $shelfOptions['includeSuppressed'], 'Shelf List suppression options have the exact labels and order.');

$temporaryOptions = locationFixtureOptions($pdo, $temporaryParameters);
locationFixtureSame($shelfOptions['college'], $temporaryOptions['college'], 'Temporary Location uses the same required College picker.');
locationFixtureSame([
    [$libraryFive, 'FC · Neilson Library'], [$librarySmith, 'SC · Neilson Library'], [$libraryZz, 'ZZ · ZZ Library'],
], $temporaryOptions['library'], 'Temporary Location library options show the home campus code and omit id-less libraries.');
locationFixtureSame($shelfOptions['includeSuppressed'], $temporaryOptions['includeSuppressed'], 'Temporary Location suppression choices match the shared contract.');

$directoryOptions = locationFixtureOptions($pdo, $directoryParameters);
locationFixtureSame($shelfOptions['college'], $directoryOptions['college'], 'Location Directory uses the same required College picker.');
locationFixtureSame([
    ['all', 'All locations'], ['yes', 'Active'], ['no', 'Inactive'],
], $directoryOptions['active'], 'Directory Active options have exact values, labels, and order.');

$shelfColumns = ['Call number', 'Volume/enumeration', 'Copy', 'Barcode', 'Title', 'Status', 'Material type', 'Last check-in', 'Item HRID'];
$shelfRows = [
    ['A', 'vol 3 no 3', 'C-3', 'SL-A1', 'Shelf fixture SL-A1', 'Missing', 'Book', '2026-01-01', 'it-shelf-a1'],
    ['A', NULL, 'C-4', 'SL-A2', 'Shelf fixture SL-A2', 'Available', 'Book', NULL, 'it-shelf-a2'],
    ['A', NULL, 'C-9', 'SL-A3', 'Shelf fixture SL-A3', 'Available', 'Book', NULL, 'it-shelf-a3'],
    ['Z', NULL, 'C-2', 'SL-Z', 'Shelf fixture SL-Z', 'Checked out', 'Book', '2026-02-02', 'it-shelf-z'],
    [NULL, NULL, 'C-8', 'NULL-001', 'Temporary fixture NULL-001', NULL, 'Book', NULL, 'it-null-001'],
    ['A', NULL, 'C-1', 'SL-B', 'Shelf fixture SL-B', 'Available', 'Book', '2026-02-01', 'it-shelf-b'],
    ['T 5', NULL, '5', 'TMP-005', 'Temporary fixture TMP-005', 'Available', 'Book', NULL, 'it-tmp-005'],
    ['0', NULL, 'C-5', 'SL-NULL', 'Shelf fixture SL-NULL', 'Missing', '(none)', NULL, 'it-shelf-null'],
];
$shelfInputs = ['college' => $collegeSmith, 'location' => $locationSmithAlpha, 'itemStatus' => '', 'includeSuppressed' => ''];
$shelfTable = locationFixtureAssertReport($pdo, $shelfReport, $shelfInputs, $shelfColumns, $shelfRows);
locationFixtureAssert(preg_match('/\nLIMIT 10000$/', $shelfTable['sql']) === 1, 'Shelf List table and CSV use the 10000 row cap.');
foreach ([
    [1, [$shelfRows[0]], 'limit one selects SL-A1 ahead of the tied SL-A2 row'],
    [2, array_slice($shelfRows, 0, 2), 'limit two ends within the tied A shelving and call-number rows'],
    [4, array_slice($shelfRows, 0, 4), 'limit four ends with SL-Z before the NULL call number at the same shelving value'],
    [5, array_slice($shelfRows, 0, 5), 'limit five includes NULL-001 after SL-Z and excludes the later NULL-shelving SL-NULL row'],
    [7, array_slice($shelfRows, 0, 7), 'limit seven still excludes the NULL-shelving SL-NULL row'],
] as $shelfLimitCase) {
    $shelfLimitSql = preg_replace('/LIMIT 10000/', 'LIMIT ' . $shelfLimitCase[0], $definitions['shelf-list-by-location']['sql_template']);
    $limitedShelf = locationFixtureAssertReport($pdo, $shelfReport, $shelfInputs, $shelfColumns, $shelfLimitCase[1], $shelfLimitSql);
    locationFixtureAssert(preg_match('/\nLIMIT ' . $shelfLimitCase[0] . '$/', $limitedShelf['sql']) === 1, 'Shelf List ' . $shelfLimitCase[2] . ' in table and export.');
}
locationFixtureAssertReport($pdo, $shelfReport, ['college' => '__all__', 'location' => $locationSmithAlpha, 'itemStatus' => '', 'includeSuppressed' => 'no'], $shelfColumns, $shelfRows);
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeFive, 'location' => $locationSmithAlpha, 'itemStatus' => '', 'includeSuppressed' => 'no'], $shelfColumns, []);
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeStale, 'location' => $locationSmithAlpha, 'itemStatus' => '', 'includeSuppressed' => 'no'], $shelfColumns, []);
$staleShelfRow = ['STALE 1', NULL, '1', 'STALE-001', 'Temporary fixture STALE-001', 'Missing', 'Book', NULL, 'it-stale-001'];
locationFixtureAssertReport($pdo, $shelfReport, ['college' => '__all__', 'location' => $locationStale, 'itemStatus' => '', 'includeSuppressed' => 'no'], $shelfColumns, [$staleShelfRow]);
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeStale, 'location' => $locationStale, 'itemStatus' => '', 'includeSuppressed' => 'no'], $shelfColumns, []);
$shelfWithSuppressed = array_slice($shelfRows, 0, 6);
$shelfWithSuppressed[] = ['A', NULL, 'C-6', 'SL-SUP', 'Shelf fixture SL-SUP', 'Available', 'Book', NULL, 'it-shelf-sup'];
$shelfWithSuppressed[] = $shelfRows[6];
$shelfWithSuppressed[] = $shelfRows[7];
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeSmith, 'location' => $locationSmithAlpha, 'itemStatus' => '', 'includeSuppressed' => 'yes'], $shelfColumns, $shelfWithSuppressed);
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeSmith, 'location' => $locationSmithAlpha, 'itemStatus' => 'Future', 'includeSuppressed' => 'yes'], $shelfColumns, []);
locationFixtureAssertReport($pdo, $shelfReport, ['college' => $collegeSmith, 'location' => $locationSmithAlpha, 'itemStatus' => 'Missing', 'includeSuppressed' => ''], $shelfColumns, [$shelfRows[0], $shelfRows[7]]);

foreach ($statusNames as $index => $status) {
    $statusNumber = $index + 1;
    $expectedStatusRow = [[NULL, NULL, NULL, 'STATUS-' . $statusNumber, NULL, $status, '(none)', NULL, 'it-status-' . $statusNumber]];
    locationFixtureAssertReport(
        $pdo,
        $shelfReport,
        ['college' => $collegeSmith, 'location' => $locationStatus, 'itemStatus' => $status, 'includeSuppressed' => 'no'],
        $shelfColumns,
        $expectedStatusRow
    );
}
$statusAny = locationFixtureRun($pdo, $shelfReport, ['college' => $collegeSmith, 'location' => $locationStatus]);
locationFixtureSame(21, count($statusAny['rows']), 'The optional blank item status means any of the 21 listed statuses.');

$temporaryColumns = ['Barcode', 'Title', 'Call number', 'Permanent location', 'Temporary location', 'Effective location', 'Status', 'Last updated'];
$temporarySmithRows = [
    ['NULL-001', 'Temporary fixture NULL-001', NULL, 'Alpha Stacks', 'Alpha Stacks', 'Alpha Stacks', NULL, '2026-01-08'],
    ['TMP-001', 'Temporary fixture TMP-001', 'T 1', 'Alpha Stacks', 'Alpha Stacks', 'Alpha Stacks', 'Checked out', '2026-01-01'],
    ['TMP-002', 'Temporary fixture TMP-002', 'T 2', 'Alpha Stacks', 'Beta Stacks', 'Beta Stacks', 'Missing', NULL],
    ['TMP-007', 'Temporary fixture TMP-007', 'T 7', 'Alpha Stacks', 'Beta Stacks', 'Suppressed Only', 'Available', '2026-04-01'],
];
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => $collegeSmith, 'library' => $librarySmith, 'includeSuppressed' => ''], $temporaryColumns, $temporarySmithRows);
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => $collegeSmith, 'library' => '', 'includeSuppressed' => ''], $temporaryColumns, $temporarySmithRows);
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => '__all__', 'library' => $librarySmith, 'includeSuppressed' => 'no'], $temporaryColumns, $temporarySmithRows);
$temporaryFiveRows = [
    ['TMP-005', 'Temporary fixture TMP-005', 'T 5', 'Alpha Stacks', 'Alpha Stacks', 'Alpha Stacks', 'Available', '2026-03-04'],
];
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => $collegeFive, 'library' => '', 'includeSuppressed' => 'no'], $temporaryColumns, $temporaryFiveRows);
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => '__all__', 'library' => $libraryFive, 'includeSuppressed' => 'no'], $temporaryColumns, $temporaryFiveRows);
$temporaryWithSuppressed = [
    ['TMP-003', 'Temporary fixture TMP-003', 'T 3', 'Alpha Stacks', 'Alpha Stacks', 'Alpha Stacks', 'Available', '2026-03-04'],
    $temporarySmithRows[0], $temporarySmithRows[1], $temporarySmithRows[2], $temporarySmithRows[3],
];
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => $collegeSmith, 'library' => $librarySmith, 'includeSuppressed' => 'yes'], $temporaryColumns, $temporaryWithSuppressed);
$temporaryStaleRow = ['STALE-001', 'Temporary fixture STALE-001', 'STALE 1', 'Stale Lookup', 'Beta Stacks', 'Stale Lookup', 'Missing', NULL];
$temporaryAllRows = [
    $temporarySmithRows[0], $temporaryFiveRows[0], $temporarySmithRows[1], $temporarySmithRows[2], $temporarySmithRows[3],
    $temporaryStaleRow,
    ['TMP-006', NULL, 'T 6', '(none)', '(none)', '(none)', 'Missing', NULL],
];
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => '__all__', 'library' => '', 'includeSuppressed' => 'no'], $temporaryColumns, $temporaryAllRows);
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => $collegeStale, 'library' => '', 'includeSuppressed' => 'no'], $temporaryColumns, []);
locationFixtureAssertReport($pdo, $temporaryReport, ['college' => '__all__', 'library' => $libraryStale, 'includeSuppressed' => 'no'], $temporaryColumns, []);
$temporarySmallSql = preg_replace('/LIMIT 10000$/', 'LIMIT 3', $definitions['items-in-temporary-location']['sql_template']);
$temporarySmallRows = [
    $temporaryWithSuppressed[0], $temporaryWithSuppressed[1], $temporaryFiveRows[0],
];
$temporarySmall = locationFixtureAssertReport(
    $pdo,
    $temporaryReport,
    ['college' => '__all__', 'library' => '', 'includeSuppressed' => 'yes'],
    $temporaryColumns,
    $temporarySmallRows,
    $temporarySmallSql
);
locationFixtureAssert(preg_match('/\nLIMIT 3$/', $temporarySmall['sql']) === 1, 'A small Temporary Location limit applies to the table and export in exact order.');

$directoryColumns = ['College', 'Library', 'Location name', 'Code', 'Discovery display name', 'Active', 'Items'];
$directoryAllRows = [
    ['Five Colleges', 'Neilson Library', 'Alpha Stacks', 'ALPHA-FC', 'FC Alpha', '(unknown)', '2'],
    ['Smith College', 'Neilson Library', 'Alpha Stacks', 'ALPHA-SC', 'SC Alpha', 'Yes', '9'],
    ['Smith College', 'Neilson Library', 'Beta Stacks', 'BETA', 'SC Beta', 'No', '2'],
    ['Smith College', 'Neilson Library', 'Empty Room', 'EMPTY', 'Empty Room', 'Yes', '0'],
    ['Smith College', 'Neilson Library', 'Statuses', 'STATUSES', 'Statuses', 'Yes', '21'],
    ['Smith College', 'Neilson Library', 'Suppressed Only', 'SUPP', 'Suppressed Only', 'No', '2'],
    ['Smith College', 'Neilson Library', 'Unknown State', 'UNKNOWN', 'Unknown State', '(unknown)', '1'],
    ['ZZ Campus', 'ZZ Library', 'Zeta Shelf', 'ZETA', 'Zeta Shelf', 'Yes', '0'],
    ['ZZ Campus', 'ZZ Library', '(none)', 'NULL-NAME', NULL, 'Yes', '0'],
    ['(none)', '(none)', 'Orphan Shelf', NULL, NULL, '(unknown)', '0'],
    ['(none)', '(none)', 'Stale Lookup', 'STALE', 'Stale', 'Yes', '1'],
];
locationFixtureAssertReport($pdo, $directoryReport, ['college' => '__all__', 'active' => ''], $directoryColumns, $directoryAllRows);
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeSmith, 'active' => 'all'], $directoryColumns, array_slice($directoryAllRows, 1, 6));
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeSmith, 'active' => 'yes'], $directoryColumns, array_merge(array_slice($directoryAllRows, 1, 1), array_slice($directoryAllRows, 3, 1), array_slice($directoryAllRows, 4, 1)));
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeSmith, 'active' => 'no'], $directoryColumns, [
    $directoryAllRows[2], $directoryAllRows[5],
]);
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeFive, 'active' => 'all'], $directoryColumns, [$directoryAllRows[0]]);
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeZz, 'active' => 'all'], $directoryColumns, [$directoryAllRows[7], $directoryAllRows[8]]);
locationFixtureAssertReport($pdo, $directoryReport, ['college' => $collegeStale, 'active' => 'all'], $directoryColumns, []);
locationFixtureAssertReport($pdo, $directoryReport, ['college' => '__all__', 'active' => 'yes'], $directoryColumns, [
    $directoryAllRows[1], $directoryAllRows[3], $directoryAllRows[4], $directoryAllRows[7], $directoryAllRows[8], $directoryAllRows[10],
]);

$directorySmith = locationFixtureRun($pdo, $directoryReport, ['college' => $collegeSmith, 'active' => 'all']);
$smithItems = 0;
foreach ($directorySmith['rows'] as $row) {
    $smithItems += (int)$row[6];
}
locationFixtureSame(35, $smithItems, 'Smith Directory counts include the suppressed-only item and every item at effective locations.');
$directorySmallSql = preg_replace('/LIMIT 10000$/', 'LIMIT 2', $definitions['location-directory']['sql_template']);
$directorySmallRows = array_slice($directoryAllRows, 0, 2);
$directorySmall = locationFixtureAssertReport($pdo, $directoryReport, ['college' => '__all__', 'active' => 'all'], $directoryColumns, $directorySmallRows, $directorySmallSql);
locationFixtureAssert(preg_match('/\nLIMIT 2$/', $directorySmall['sql']) === 1, 'Directory table and export can enforce a smaller numeric limit.');

fwrite(STDOUT, "PASS: RPT-047 synthetic PostgreSQL exact rows, options, top-N shelf order, home-location filters, status/suppression, Active, dates, and export caps\n");
