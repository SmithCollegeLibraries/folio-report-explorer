<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/FolioSchemaService.php';
require_once __DIR__ . '/../services/SqlBuilderService.php';
require_once __DIR__ . '/../services/LdpSqlPolicyService.php';
require_once __DIR__ . '/../models/ReportTemplate.php';
require_once __DIR__ . '/../services/MigrationService.php';
require_once __DIR__ . '/support/SeedSqlLiteralDecoder.php';
require_once __DIR__ . '/support/ItemCountCampusReportFixture.php';
require_once __DIR__ . '/support/ItemCountCampusMigrationRunFixture.php';

function rpt044Assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function rpt044ParseSqlValues(string $statement): array
{
    $valuesOffset = strpos($statement, 'VALUES');
    $columnsStart = strpos($statement, '(', strpos($statement, '`report_templates`'));
    $columnsEnd = $columnsStart === false ? false : strpos($statement, ')', $columnsStart + 1);
    $offset = $valuesOffset === false ? false : strpos($statement, '(', $valuesOffset + 6);
    rpt044Assert($offset !== false, 'Report 10 seed row has a VALUES clause.');
    rpt044Assert($columnsEnd !== false && $columnsEnd < $valuesOffset, 'Report 10 seed row declares its columns.');
    $columns = array_map('trim', explode(',', substr($statement, $columnsStart + 1, $columnsEnd - $columnsStart - 1)));
    $columns = array_map(function ($column) { return trim($column, " `\t\n\r\0\x0B"); }, $columns);
    $values = [];
    $length = strlen($statement);
    $offset++;
    while ($offset < $length) {
        while ($offset < $length && ctype_space($statement[$offset])) $offset++;
        if ($statement[$offset] === ')') break;
        if ($statement[$offset] === "'") {
            $values[] = seedReportPolicyDecode(seedReportPolicyScanQuotedValue($statement, $offset));
        } else {
            $valueStart = $offset;
            while ($offset < $length && $statement[$offset] !== ',' && $statement[$offset] !== ')') $offset++;
            $values[] = trim(substr($statement, $valueStart, $offset - $valueStart));
        }
        while ($offset < $length && ctype_space($statement[$offset])) $offset++;
        if ($statement[$offset] === ',') {
            $offset++;
            continue;
        }
        break;
    }
    return ['columns' => $columns, 'values' => $values];
}

$seedSql = file_get_contents(__DIR__ . '/../../mysql/seed_reports.sql');
rpt044Assert(is_string($seedSql), 'Read the report seed file.');
$reportStatement = null;
foreach (explode('REPLACE INTO `report_templates`', $seedSql) as $statement) {
    if (strpos($statement, "'item-count-by-material-and-campus'") !== false) {
        $reportStatement = 'REPLACE INTO `report_templates`' . $statement;
        break;
    }
}
rpt044Assert(is_string($reportStatement), 'Find report 10 in the seed file.');
$parsedSeed = rpt044ParseSqlValues($reportStatement);
$rowValues = $parsedSeed['values'];
rpt044Assert(count($rowValues) === count($parsedSeed['columns']), 'Report 10 seed row matches its declared column count.');
rpt044Assert(count($rowValues) === 12, 'Report 10 seed row retains its 12 original columns.');
$report = array_combine($parsedSeed['columns'], $rowValues);
$expectedCampusOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name';
$expectedSeedRow = [
    'id' => '10',
    'slug' => 'item-count-by-material-and-campus',
    'name' => 'Item Count by Material Type and Campus',
    'description' => 'Counts items grouped by material type and campus. Select a campus or filter by material type.',
    'category' => 'inventory',
    'sql_template' => rpt044ExpectedSql(),
    'parameters' => $report['parameters'],
    'default_limit' => '10000',
    'is_active' => '1',
    'created_by' => 'manual',
    'created_at' => '2026-02-17 21:14:55',
    'updated_at' => '2026-02-17 21:44:10',
];
rpt044Assert($report === $expectedSeedRow, 'Seed report 10 changes only the SQL table reference and campus options.');
$decodedParameters = json_decode($report['parameters'], true);
rpt044Assert($decodedParameters === rpt044ExpectedParameters($expectedCampusOptions), 'Decoded report parameters change only campusName.options_sql.');
rpt044Assert(strpos($report['sql_template'], 'LEFT JOIN inventory.loccampus__t lct ON llt.campus_id = lct.id') !== false, 'The report SQL uses the exact LDP campus join.');
rpt044Assert($decodedParameters[1]['options_sql'] === $expectedCampusOptions, 'The Campus dropdown uses the real campus table.');

class Rpt044SeedReportTemplate extends app\models\ReportTemplate
{
    public $slug;
    public $sql_template;
    public $parameters;
    public $default_limit;
}

$template = new Rpt044SeedReportTemplate();
$template->sql_template = $report['sql_template'];
$template->parameters = $report['parameters'];
$template->default_limit = (int)$report['default_limit'];
$boundReport = $template->bindParams([]);
app\services\LdpSqlPolicyService::validate($boundReport['sql']);
app\services\LdpSqlPolicyService::validate($decodedParameters[1]['options_sql']);

$migrationPath = __DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql';
$migration = file_get_contents($migrationPath);
rpt044Assert(is_string($migration), 'Read migration 076.');
$migrationStatements = app\services\MigrationService::splitSqlStatements($migration);
rpt044Assert(count($migrationStatements) === 2, 'Migration 076 has two independently guarded updates.');
rpt044Assert(strpos($migration, '\\') === false && stripos($migration, ' LIKE ') === false, 'Migration 076 has no backslash escapes or LIKE guards.');
rpt044Assert(stripos($migration, 'INSERT') === false && stripos($migration, 'REPLACE INTO') === false, 'Migration 076 does not insert or upsert report rows.');
rpt044Assert(substr_count($migration, 'updated_at = updated_at') === 2, 'Both updates preserve the historical timestamp.');
rpt044Assert(strpos($migrationStatements[0], 'LOCATE(') !== false && strpos($migrationStatements[0], 'sql_template = REPLACE(') !== false, 'The SQL field update is guarded by its own stale fragment.');
rpt044Assert(strpos($migrationStatements[0], "LOCATE(BINARY 'inventory.\"loc-campus__t\"', BINARY sql_template)") !== false
    && substr_count($migrationStatements[1], "BINARY 'inventory.\"loc-campus__t\"'") === 1, 'Both stale-reference guards compare bytes.');
rpt044Assert(strpos($migrationStatements[1], 'JSON_SEARCH(') !== false && strpos($migrationStatements[1], 'JSON_UNQUOTE(') !== false && strpos($migrationStatements[1], 'JSON_SET(') !== false, 'The campusName option path is found, decoded and set through JSON functions.');
rpt044Assert(strpos($migrationStatements[1], "JSON_SEARCH(LOWER(parameters), 'all', 'campusname'") !== false && strpos($migrationStatements[1], 'JSON_LENGTH(') !== false, 'The option update requires a unique engine-independent case-insensitive name match.');
rpt044Assert(strpos($migrationStatements[1], "JSON_SEARCH(parameters, 'one', 'campusName'") !== false, 'The option update finds the exact case-sensitive campusName path.');
$campusNamePath = "JSON_UNQUOTE(JSON_SEARCH(parameters, 'one', 'campusName', NULL, '$[*].name'))";
rpt044Assert(strpos($migrationStatements[1], $campusNamePath . ' = CONCAT(') !== false
    && strpos($migrationStatements[1], 'SUBSTRING_INDEX(' . $campusNamePath . ", ']', 1)") !== false
    && strpos($migrationStatements[1], "'].name'") !== false, 'The option update accepts only the exact top-level name path shape.');
rpt044Assert(strpos($migration, 'REGEXP') === false, 'The option update does not depend on engine-specific regular expressions.');
rpt044Assert(strpos($migrationStatements[1], 'BINARY JSON_EXTRACT') !== false && strpos($migrationStatements[1], 'JSON_QUOTE(JSON_UNQUOTE(') !== false, 'The option update skips lossy JSON decode/re-encode round trips.');
foreach ($migrationStatements as $statement) {
    rpt044Assert(strpos($statement, "WHERE slug = 'item-count-by-material-and-campus'") !== false, 'Each update selects report 10 by slug.');
}
$riskMethod = new ReflectionMethod(app\services\MigrationService::class, 'nonIdempotentRiskReasons');
if (PHP_VERSION_ID < 80100) $riskMethod->setAccessible(true);
rpt044Assert($riskMethod->invoke(null, $migration) === [], 'Migration 076 has no non-idempotent risk reasons.');

final class Rpt044RecognitionDatabase
{
    public $report;

    public function __construct($report)
    {
        $this->report = $report;
    }

    public function createCommand($sql = null, array $params = [])
    {
        return new Rpt044RecognitionCommand($this, $sql, $params);
    }
}

final class Rpt044RecognitionCommand
{
    private $database;
    private $sql;
    private $params;

    public function __construct($database, $sql, array $params)
    {
        $this->database = $database;
        $this->sql = $sql;
        $this->params = $params;
    }

    public function queryOne()
    {
        rpt044Assert(strpos((string)$this->sql, 'FROM report_templates') !== false, 'Recognition reads report_templates.');
        rpt044Assert(strpos((string)$this->sql, 'WHERE slug = :slug') !== false, 'Recognition filters by the bound slug.');
        rpt044Assert(($this->params[':slug'] ?? null) === 'item-count-by-material-and-campus', 'Recognition binds the report slug through :slug.');
        return $this->database->report === null ? false : $this->database->report;
    }
}

function rpt044MockReport(bool $oldSql, bool $oldCampusOptions, bool $oldUnrelatedOptions = false): array
{
    $campusOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory.'
        . ($oldCampusOptions ? '"loc-campus__t"' : 'loccampus__t') . ' ORDER BY name';
    $parameters = rpt044ExpectedParameters($campusOptions);
    if ($oldUnrelatedOptions) {
        $parameters[] = ['name' => 'otherFilter', 'options_sql' => 'inventory."loc-campus__t"'];
    }
    return [
        'sql_template' => $oldSql ? rpt044ExpectedSql(true) : rpt044ExpectedSql(),
        'parameters' => json_encode($parameters),
    ];
}

$recognize = new ReflectionMethod(app\services\MigrationService::class, 'migrationAppearsApplied');
if (PHP_VERSION_ID < 80100) $recognize->setAccessible(true);
foreach ([
    [rpt044MockReport(true, false), false, 'Reject 076 when sql_template is stale.'],
    [rpt044MockReport(false, true), false, 'Reject 076 when campusName.options_sql is stale.'],
    [rpt044MockReport(true, true), false, 'Reject 076 when both report fields are stale.'],
    [rpt044MockReport(false, false), true, 'Recognize 076 when both report fields are fixed.'],
    [rpt044MockReport(false, false, true), true, 'Ignore stale text in an unrelated parameter.'],
] as $case) {
    $db = new Rpt044RecognitionDatabase($case[0]);
    rpt044Assert($recognize->invoke(null, $db, '076_item_count_campus_table.sql') === $case[1], $case[2]);
}
rpt044Assert($recognize->invoke(null, new Rpt044RecognitionDatabase(null), '076_item_count_campus_table.sql'), 'Recognize 076 when report 10 is absent.');
set_error_handler(function ($severity, $message) { throw new ErrorException($message, 0, $severity); });
try {
    $nonStringOptions = [
        'sql_template' => rpt044ExpectedSql(),
        'parameters' => json_encode([['name' => 'campusName', 'options_sql' => ['inventory."loc-campus__t"']]]),
    ];
    rpt044Assert($recognize->invoke(null, new Rpt044RecognitionDatabase($nonStringOptions), '076_item_count_campus_table.sql'), 'Ignore a non-string campusName.options_sql during recognition.');
} finally {
    restore_error_handler();
}

function rpt044RunFiles(): array
{
    static $directory;
    if ($directory === null) {
        $directory = sys_get_temp_dir() . '/rpt044-run-' . bin2hex(random_bytes(5));
        mkdir($directory);
        file_put_contents($directory . '/002_earlier_non075.sql', 'SELECT 1;');
        file_put_contents($directory . '/076_item_count_campus_table.sql', (string)file_get_contents(__DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql'));
    }
    return app\services\MigrationService::discoverMigrationFiles($directory);
}

function rpt044Run(array $report, array $ledger = [], bool $dryRun = false): array
{
    $db = new Rpt044RunDatabase($report);
    $db->ledger = $ledger;
    $result = app\services\MigrationService::run($db, dirname(rpt044RunFiles()[0]['path']), $dryRun);
    return [$db, $result];
}

$files = rpt044RunFiles();
$fileChecksums = array_column($files, 'checksum', 'filename');
$expected076Statements = app\services\MigrationService::splitSqlStatements($migration);
$oldOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory."loc-campus__t" ORDER BY name';
$seedStaleReport = [
    'slug' => 'item-count-by-material-and-campus',
    'sql_template' => rpt044ExpectedSql(true),
    'parameters' => json_encode(rpt044ExpectedParameters($oldOptions)),
];
list($appliedDb, $appliedResult) = rpt044Run($seedStaleReport);
rpt044Assert(($appliedResult['applied'] ?? []) === ['076_item_count_campus_table.sql'], 'The empty-ledger run executes stale 076.');
rpt044Assert($appliedDb->executed === $expected076Statements, 'The stale empty-ledger run executes the exact 076 statement sequence.');
rpt044Assert(($appliedResult['baselined'] ?? []) === ['002_earlier_non075.sql'], 'The empty-ledger run baselines an earlier non-075 migration passed beside 076.');
rpt044Assert($appliedDb->report['sql_template'] === rpt044ExpectedSql(), 'The run persists the repaired report SQL.');
$persistedParameters = json_decode($appliedDb->report['parameters'], true);
rpt044Assert($persistedParameters[1]['options_sql'] === 'SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name', 'The run persists the repaired Campus options.');
$recordedChecksums = array_column($appliedDb->ledger, 'checksum', 'filename');
rpt044Assert(($recordedChecksums['002_earlier_non075.sql'] ?? null) === $fileChecksums['002_earlier_non075.sql'], 'The empty-ledger run records the earlier migration checksum.');
rpt044Assert(($recordedChecksums['076_item_count_campus_table.sql'] ?? null) === hash_file('sha256', __DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql'), 'The empty-ledger run records the exact 076 filename and checksum.');
$applied076Rows = array_filter($appliedDb->ledger, function ($row) { return $row['filename'] === '076_item_count_campus_table.sql'; });
rpt044Assert(count($applied076Rows) === 1, 'The stale empty-ledger run records exactly one 076 ledger row.');
$fixedReport = [
    'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(),
    'parameters' => json_encode(rpt044ExpectedParameters('SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name')),
];
list($fixedDb, $fixedResult) = rpt044Run($fixedReport);
rpt044Assert(($fixedResult['baselined'] ?? []) === ['002_earlier_non075.sql', '076_item_count_campus_table.sql'], 'The empty-ledger run baselines 076 when both report fields are already fixed.');
rpt044Assert($fixedDb->report === $fixedReport, 'Baselining fixed 076 leaves the report unchanged.');
rpt044Assert($fixedDb->executed === [], 'The fixed empty-ledger run does not execute 076 statements.');
$fixed076Rows = array_filter($fixedDb->ledger, function ($row) { return $row['filename'] === '076_item_count_campus_table.sql'; });
rpt044Assert(count($fixed076Rows) === 1, 'The fixed empty-ledger run records exactly one 076 ledger row.');

$ownerEdited = ['slug' => 'item-count-by-material-and-campus', 'sql_template' => 'SELECT name FROM "inventory"."loc-campus__t"', 'parameters' => '[]'];
list($emptyOwnerDb, $emptyOwnerResult) = rpt044Run($ownerEdited);
rpt044Assert(!in_array('076_item_count_campus_table.sql', array_column($emptyOwnerDb->ledger, 'filename'), true), 'The empty-ledger run does not record 076 while owner-edited SQL remains stale.');
rpt044Assert(($emptyOwnerResult['dryRun'] ?? true) === false, 'The empty-ledger stale run continues successfully.');
rpt044Assert(count($emptyOwnerResult['warnings'] ?? []) === 1 && strpos($emptyOwnerResult['warnings'][0], 'item-count-by-material-and-campus') !== false && strpos($emptyOwnerResult['warnings'][0], 'sql_template') !== false && strpos($emptyOwnerResult['warnings'][0], 'owner repair needed') !== false, 'The empty-ledger run returns a warning with the slug, stale field, and owner repair instruction.');
$ordinaryLedger = [['filename' => '002_earlier_non075.sql', 'checksum' => $fileChecksums['002_earlier_non075.sql'], 'execution_ms' => 0]];
list($ordinaryOwnerDb, $ordinaryOwnerResult) = rpt044Run($ownerEdited, $ordinaryLedger);
rpt044Assert(!in_array('076_item_count_campus_table.sql', array_column($ordinaryOwnerDb->ledger, 'filename'), true), 'The ordinary-ledger run does not record 076 while owner-edited SQL remains stale.');
rpt044Assert(($ordinaryOwnerResult['dryRun'] ?? true) === false, 'The ordinary-ledger stale run continues successfully.');
rpt044Assert(count($ordinaryOwnerResult['warnings'] ?? []) === 1 && strpos($ordinaryOwnerResult['warnings'][0], 'sql_template') !== false && strpos($ordinaryOwnerResult['warnings'][0], 'owner repair needed') !== false, 'The ordinary-ledger run returns a warning when owner-edited SQL remains stale.');

foreach ([
    'array-valued' => ['campusName'],
    'object-valued' => ['variant' => 'campusName'],
    'nested-array-valued' => [['campusName']],
] as $nameShape => $name) {
    $nestedNameReport = [
        'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(),
        'parameters' => json_encode([['name' => $name, 'options_sql' => $oldOptions]]),
    ];
    list($nestedNameDb, $nestedNameResult) = rpt044Run($nestedNameReport, $ordinaryLedger);
    rpt044Assert($nestedNameDb->report === $nestedNameReport, "The {$nameShape} name case leaves the report row unchanged.");
    rpt044Assert(count($nestedNameResult['warnings'] ?? []) === 1 && strpos($nestedNameResult['warnings'][0], 'campusName.options_sql') !== false, "The {$nameShape} name case returns an owner repair warning.");
    rpt044Assert(!in_array('076_item_count_campus_table.sql', array_column($nestedNameDb->ledger, 'filename'), true), "The {$nameShape} name case does not ledger 076.");
}

$nonStringOptions = [
    'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(true),
    'parameters' => json_encode([['name' => 'campusName', 'options_sql' => ['inventory."loc-campus__t"']]]),
];
list($nonStringDb, $nonStringResult) = rpt044Run($nonStringOptions);
$nonStringParameters = json_decode($nonStringDb->report['parameters'], true);
rpt044Assert($nonStringDb->report['sql_template'] === rpt044ExpectedSql(), 'The SQL template is repaired alongside non-string options_sql.');
rpt044Assert($nonStringParameters[0]['options_sql'] === ['inventory."loc-campus__t"'], 'Non-string campusName.options_sql is preserved.');
rpt044Assert(!empty($nonStringResult['applied']) && empty($nonStringResult['warnings'] ?? []), 'A non-string options_sql does not keep repaired migration 076 stale.');

$invalidParameters = [
    'slug' => 'item-count-by-material-and-campus', 'sql_template' => rpt044ExpectedSql(), 'parameters' => '{"name":"campusName"}',
];
list($invalidParametersDb, $invalidParametersResult) = rpt044Run($invalidParameters);
rpt044Assert(!in_array('076_item_count_campus_table.sql', array_column($invalidParametersDb->ledger, 'filename'), true), 'A non-array parameters value does not ledger 076.');
$invalidParametersWarning = implode(' ', $invalidParametersResult['warnings'] ?? []);
rpt044Assert(strpos($invalidParametersWarning, 'parameters field that is not a JSON array') !== false && strpos($invalidParametersWarning, 'still references loc-campus__t in parameters') === false, 'A malformed parameters warning describes an uncheckable value without claiming it contains the old table.');

list($dryRunDb, $dryRunResult) = rpt044Run($seedStaleReport, [], true);
rpt044Assert(empty($dryRunDb->writes) && empty($dryRunDb->executed) && $dryRunDb->ledger === [] && $dryRunDb->report === $seedStaleReport, 'The empty-ledger dry run leaves report and ledger data unchanged and executes no migrations.');
$runDirectory = dirname($files[0]['path']);
@unlink($runDirectory . '/002_earlier_non075.sql');
@unlink($runDirectory . '/076_item_count_campus_table.sql');
@rmdir($runDirectory);

echo "PASS: RPT-044 seed, policy, migration risk and recognition checks\n";
