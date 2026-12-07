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

function rpt044Assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function rpt044DecodeMysqlString(string $value): string
{
    $decoded = '';
    $length = strlen($value);
    for ($index = 0; $index < $length; $index++) {
        if ($value[$index] !== '\\' || $index + 1 >= $length) {
            $decoded .= $value[$index];
            continue;
        }
        $index++;
        switch ($value[$index]) {
            case '0': $decoded .= "\0"; break;
            case 'b': $decoded .= "\x08"; break;
            case 'n': $decoded .= "\n"; break;
            case 'r': $decoded .= "\r"; break;
            case 't': $decoded .= "\t"; break;
            case 'Z': $decoded .= "\x1a"; break;
            default: $decoded .= $value[$index]; break;
        }
    }
    return $decoded;
}

function rpt044ParseSqlValues(string $statement): array
{
    $valuesOffset = strpos($statement, 'VALUES');
    $offset = $valuesOffset === false ? false : strpos($statement, '(', $valuesOffset + 6);
    rpt044Assert($offset !== false, 'Report 10 seed row has a VALUES clause.');
    $values = [];
    $length = strlen($statement);
    $offset++;
    while ($offset < $length) {
        while ($offset < $length && ctype_space($statement[$offset])) $offset++;
        if ($statement[$offset] === ')') break;
        if ($statement[$offset] === "'") {
            $offset++;
            $value = '';
            $closed = false;
            while ($offset < $length) {
                $character = $statement[$offset];
                if ($character === '\\' && $offset + 1 < $length) {
                    $value .= $character . $statement[$offset + 1];
                    $offset += 2;
                    continue;
                }
                if ($character === "'") {
                    if ($offset + 1 < $length && $statement[$offset + 1] === "'") {
                        $value .= "''";
                        $offset += 2;
                        continue;
                    }
                    $offset++;
                    $closed = true;
                    break;
                }
                $value .= $character;
                $offset++;
            }
            rpt044Assert($closed, 'Report 10 seed row has closed SQL string values.');
            $values[] = rpt044DecodeMysqlString($value);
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
    return $values;
}

function rpt044ExpectedSql(bool $oldCampusName = false): string
{
    $campusTable = $oldCampusName ? 'inventory."loc-campus__t"' : 'inventory.loccampus__t';
    return "SELECT\n"
        . "    mtt.name AS \"Material Type\",\n"
        . "    lct.name AS \"Campus\",\n"
        . "    COUNT(it.id) AS \"Item Count\"\n"
        . "FROM inventory.item__t it\n"
        . "LEFT JOIN inventory.material_type__t mtt ON it.material_type_id = mtt.id\n"
        . "LEFT JOIN inventory.location__t llt ON it.effective_location_id = llt.id\n"
        . "LEFT JOIN {$campusTable} lct ON llt.campus_id = lct.id\n"
        . "WHERE mtt.name LIKE :materialType\n"
        . "  AND lct.name LIKE :campusName\n"
        . "GROUP BY mtt.name, lct.name\n"
        . "ORDER BY mtt.name";
}

function rpt044ExpectedParameters(string $campusOptionsSql): array
{
    return [
        [
            'name' => 'materialType', 'type' => 'text', 'wrap' => 'like', 'label' => 'Material Type',
            'default' => '', 'required' => false, 'description' => 'Partial match on material type name',
            'placeholder' => 'Filter by material type',
        ],
        [
            'name' => 'campusName', 'type' => 'select', 'wrap' => 'like', 'label' => 'Campus',
            'default' => '', 'required' => false, 'description' => 'Filter by campus name',
            'options_sql' => $campusOptionsSql, 'placeholder' => 'All campuses',
        ],
    ];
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
$rowValues = rpt044ParseSqlValues($reportStatement);
rpt044Assert(count($rowValues) === 12, 'Report 10 seed row retains its 12 original columns.');
$columns = ['id', 'slug', 'name', 'description', 'category', 'sql_template', 'parameters', 'default_limit', 'is_active', 'created_by', 'created_at', 'updated_at'];
$report = array_combine($columns, $rowValues);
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
rpt044Assert(strpos($migrationStatements[1], 'JSON_SEARCH(') !== false && strpos($migrationStatements[1], 'JSON_UNQUOTE(') !== false && strpos($migrationStatements[1], 'JSON_SET(') !== false, 'The campusName option path is found, decoded and set through JSON functions.');
foreach ($migrationStatements as $statement) {
    rpt044Assert(strpos($statement, "WHERE slug = 'item-count-by-material-and-campus'") !== false, 'Each update selects report 10 by slug.');
}
$riskMethod = new ReflectionMethod(app\services\MigrationService::class, 'nonIdempotentRiskReasons');
if (PHP_VERSION_ID < 80100) $riskMethod->setAccessible(true);
rpt044Assert($riskMethod->invoke(null, $migration) === [], 'Migration 076 has no non-idempotent risk reasons.');

final class Rpt044RecognitionDatabase
{
    public $report;
    public $executedStatements = [];
    public $ledger = [];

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
    private $insert = null;

    public function __construct($database, $sql, array $params)
    {
        $this->database = $database;
        $this->sql = $sql;
        $this->params = $params;
    }

    public function queryOne()
    {
        return $this->database->report === null ? false : $this->database->report;
    }

    public function setRawSql(string $sql)
    {
        $this->sql = $sql;
        return $this;
    }

    public function insert(string $table, array $values)
    {
        $this->insert = [$table, $values];
        return $this;
    }

    public function execute()
    {
        if ($this->insert !== null) {
            $this->database->ledger[] = $this->insert;
        } elseif ($this->sql !== null) {
            $this->database->executedStatements[] = $this->sql;
        }
        return 1;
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

$migrationFile = [
    'filename' => '076_item_count_campus_table.sql', 'path' => $migrationPath,
    'checksum' => hash_file('sha256', $migrationPath),
];
$staleDb = new Rpt044RecognitionDatabase(rpt044MockReport(false, true));
$staleBaseline = app\services\ItemCountCampusMigrationRecognitionService::baselineCurrentSchema($staleDb, [$migrationFile], false);
rpt044Assert(($staleBaseline['applied'] ?? []) === ['076_item_count_campus_table.sql'] && empty($staleBaseline['baselined']), 'The empty-ledger baseline applies 076 for a stale report.');
rpt044Assert(count($staleDb->executedStatements) === 2 && count($staleDb->ledger) === 1, 'The stale empty-ledger baseline executes both 076 statements and records it.');
$fixedDb = new Rpt044RecognitionDatabase(rpt044MockReport(false, false));
$fixedBaseline = app\services\ItemCountCampusMigrationRecognitionService::baselineCurrentSchema($fixedDb, [$migrationFile], false);
rpt044Assert(($fixedBaseline['baselined'] ?? []) === ['076_item_count_campus_table.sql'] && empty($fixedBaseline['applied']), 'The empty-ledger baseline records 076 as baselined for a fixed report.');
rpt044Assert(empty($fixedDb->executedStatements) && count($fixedDb->ledger) === 1, 'A fixed empty-ledger report skips migration execution.');
$runnerSource = file_get_contents(__DIR__ . '/../services/MigrationService.php');
rpt044Assert(strpos($runnerSource, 'ItemCountCampusMigrationRecognitionService::baselineCurrentSchema($db, $files, $dryRun)') !== false, 'The runner routes its empty-ledger path through migration 076 recognition.');

echo "PASS: RPT-044 seed, policy, migration risk and recognition checks\n";

$engineConfigs = [
    'MySQL 8' => [
        'dsn' => getenv('RPT044_MIGRATION_TEST_MYSQL_ADMIN_DSN'),
        'user' => getenv('RPT044_MIGRATION_TEST_MYSQL_ADMIN_USER'),
        'password' => getenv('RPT044_MIGRATION_TEST_MYSQL_ADMIN_PASSWORD'),
    ],
    'MariaDB 10.3' => [
        'dsn' => getenv('RPT044_MIGRATION_TEST_MARIADB_ADMIN_DSN'),
        'user' => getenv('RPT044_MIGRATION_TEST_MARIADB_ADMIN_USER'),
        'password' => getenv('RPT044_MIGRATION_TEST_MARIADB_ADMIN_PASSWORD'),
    ],
];
$configuredEngines = [];
foreach ($engineConfigs as $label => $config) {
    $present = 0;
    foreach ($config as $value) if ($value !== false && $value !== '') $present++;
    if ($present === 0) {
        fwrite(STDOUT, "SKIP: RPT-044 {$label} engine checks need a disposable admin connection.\n");
    } elseif ($present !== count($config)) {
        fwrite(STDERR, "FAIL: {$label} has a partially configured disposable admin connection.\n");
        exit(1);
    } else {
        $configuredEngines[$label] = $config;
    }
}
if (empty($configuredEngines)) {
    exit(0);
}
if (getenv('RPT044_MIGRATION_TEST_ALLOW_SCHEMA_CREATE') !== '1') {
    fwrite(STDERR, "FAIL: Set RPT044_MIGRATION_TEST_ALLOW_SCHEMA_CREATE=1 to authorize disposable schema creation.\n");
    exit(1);
}

function rpt044EngineConnection(string $dsn, string $user, string $password): yii\db\Connection
{
    $db = new yii\db\Connection(['dsn' => $dsn, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4']);
    $db->open();
    return $db;
}

function rpt044EngineSql(bool $old): string
{
    return rpt044ExpectedSql($old);
}

function rpt044EngineParameters(bool $oldCampusOptions, bool $includeOtherParameter): array
{
    $oldTable = $oldCampusOptions ? 'inventory."loc-campus__t"' : 'inventory.loccampus__t';
    $parameters = rpt044ExpectedParameters('SELECT DISTINCT name AS value, name AS label FROM ' . $oldTable . ' ORDER BY name');
    if ($includeOtherParameter) $parameters[] = ['name' => 'otherFilter', 'options_sql' => 'inventory."loc-campus__t"'];
    return $parameters;
}

function rpt044EngineRunMigration($db, string $path): int
{
    $changed = 0;
    foreach (app\services\MigrationService::splitSqlStatements((string)file_get_contents($path)) as $statement) {
        $changed += (int)$db->createCommand($statement)->execute();
    }
    return $changed;
}

function rpt044EngineFetch($db, string $slug): array
{
    return $db->createCommand('SELECT * FROM report_templates WHERE slug = :slug', [':slug' => $slug])->queryOne();
}

function rpt044EngineInsert($db, array $row): void
{
    $db->createCommand()->insert('report_templates', $row)->execute();
}

function rpt044EngineAssert($condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$engineFailures = [];
foreach ($configuredEngines as $label => $config) {
    $admin = null;
    $appDb = null;
    $schema = 'rpt044_' . bin2hex(random_bytes(6));
    $appUser = 'rpt044_' . bin2hex(random_bytes(5));
    $appPassword = bin2hex(random_bytes(16));
    try {
        rpt044EngineAssert(preg_match('/(?:^|;)dbname=/i', (string)$config['dsn']) !== 1, $label . ' admin DSN must omit dbname.');
        $admin = rpt044EngineConnection((string)$config['dsn'], (string)$config['user'], (string)$config['password']);
        $admin->createCommand('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4')->execute();
        $admin->createCommand("CREATE USER '" . $appUser . "'@'%' IDENTIFIED BY '" . $appPassword . "'")->execute();
        $admin->createCommand('GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $schema . '`.* TO ' . "'" . $appUser . "'@'%'")->execute();
        $appDb = rpt044EngineConnection(rtrim((string)$config['dsn'], ';') . ';dbname=' . $schema, $appUser, $appPassword);
        $admin->createCommand('CREATE TABLE `' . $schema . '`.report_templates ('
            . 'id INT NOT NULL PRIMARY KEY, slug VARCHAR(150) NOT NULL UNIQUE, name VARCHAR(255) NOT NULL, '
            . 'description TEXT NOT NULL, category VARCHAR(80) NOT NULL, sql_template LONGTEXT NOT NULL, '
            . 'parameters LONGTEXT NOT NULL, default_limit INT NOT NULL, is_active TINYINT NOT NULL, '
            . 'created_by VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, '
            . 'updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();

        $campusOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory."loc-campus__t" ORDER BY name';
        $seedParameters = rpt044ExpectedParameters($campusOptions);
        $report10 = [
            'id' => 10, 'slug' => 'item-count-by-material-and-campus',
            'name' => 'Item Count by Material Type and Campus',
            'description' => 'Counts items grouped by material type and campus. Select a campus or filter by material type.',
            'category' => 'inventory', 'sql_template' => rpt044EngineSql(true),
            'parameters' => json_encode($seedParameters), 'default_limit' => 10000,
            'is_active' => 1, 'created_by' => 'manual', 'created_at' => '2026-02-17 21:14:55',
            'updated_at' => '2026-02-17 21:44:10',
        ];
        rpt044EngineInsert($appDb, $report10);
        $before = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $beforeParameters = json_decode($before['parameters'], true);
        rpt044EngineAssert(strpos($before['sql_template'], 'loc-campus__t') !== false
            && $beforeParameters[1]['options_sql'] === $campusOptions, $label . ' fixture begins with both 945f431 references.');
        rpt044EngineAssert($before['sql_template'] === rpt044EngineSql(true)
            && $beforeParameters === $seedParameters, $label . ' fixture matches the complete 945f431 report 10 definition.');

        $unrelated = $beforeParameters;
        $unrelated[] = ['name' => 'otherFilter', 'options_sql' => 'inventory."loc-campus__t"'];
        $appDb->createCommand()->update('report_templates', [
            'parameters' => json_encode($unrelated), 'updated_at' => $report10['updated_at'],
        ], ['slug' => 'item-count-by-material-and-campus'])->execute();
        $otherReport = [
            'id' => 11, 'slug' => 'rpt044-unrelated-report', 'name' => 'Synthetic Other Report',
            'description' => 'Synthetic fixture.', 'category' => 'inventory',
            'sql_template' => 'SELECT * FROM inventory."loc-campus__t"',
            'parameters' => json_encode(rpt044EngineParameters(true, false)), 'default_limit' => 100,
            'is_active' => 1, 'created_by' => 'manual', 'created_at' => '2026-02-17 21:14:55',
            'updated_at' => '2026-02-17 21:44:10',
        ];
        rpt044EngineInsert($appDb, $otherReport);
        $otherBefore = rpt044EngineFetch($appDb, 'rpt044-unrelated-report');
        $currentBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $changed = rpt044EngineRunMigration($appDb, $migrationPath);
        $fixed = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $fixedParameters = json_decode($fixed['parameters'], true);
        $expectedParameters = $unrelated;
        $expectedParameters[1]['options_sql'] = 'SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name';
        rpt044EngineAssert($changed === 2, $label . ' updates the two stale report fields independently.');
        rpt044EngineAssert($fixed['sql_template'] === rpt044ExpectedSql(), $label . ' repairs the report SQL exactly.');
        rpt044EngineAssert($fixedParameters === $expectedParameters, $label . ' changes only campusName.options_sql and preserves other parameters.');
        rpt044EngineAssert((int)$appDb->createCommand("SELECT JSON_VALID(parameters) FROM report_templates WHERE slug = 'item-count-by-material-and-campus'")->queryScalar() === 1, $label . ' keeps parameters valid JSON.');
        foreach (['id', 'slug', 'name', 'description', 'category', 'default_limit', 'is_active', 'created_by', 'created_at', 'updated_at'] as $column) {
            rpt044EngineAssert($fixed[$column] === $currentBefore[$column], $label . ' preserves report column ' . $column . '.');
        }
        rpt044EngineAssert(rpt044EngineFetch($appDb, 'rpt044-unrelated-report') === $otherBefore, $label . ' leaves another report containing the old name untouched.');
        $secondRun = rpt044EngineRunMigration($appDb, $migrationPath);
        rpt044EngineAssert($secondRun === 0, $label . ' changes zero rows on a second run.');

        foreach ([
            ['sql' => false, 'options' => true, 'expected' => 1],
            ['sql' => true, 'options' => false, 'expected' => 1],
        ] as $case) {
            $caseParameters = rpt044EngineParameters($case['options'], true);
            $appDb->createCommand()->update('report_templates', [
                'sql_template' => rpt044EngineSql($case['sql']), 'parameters' => json_encode($caseParameters),
                'updated_at' => $report10['updated_at'],
            ], ['slug' => 'item-count-by-material-and-campus'])->execute();
            $oneSidedBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
            $oneSidedChanged = rpt044EngineRunMigration($appDb, $migrationPath);
            $oneSidedAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
            $oneSidedParameters = json_decode($oneSidedAfter['parameters'], true);
            rpt044EngineAssert($oneSidedChanged === $case['expected'], $label . ' repairs a one-sided stale field.');
            rpt044EngineAssert($oneSidedAfter['sql_template'] === rpt044ExpectedSql(), $label . ' leaves the corrected SQL field intact.');
            rpt044EngineAssert($oneSidedParameters[1]['options_sql'] === 'SELECT DISTINCT name AS value, name AS label FROM inventory.loccampus__t ORDER BY name', $label . ' leaves the corrected Campus option intact.');
            rpt044EngineAssert($oneSidedParameters[2]['options_sql'] === 'inventory."loc-campus__t"', $label . ' leaves the unrelated parameter text unchanged.');
            rpt044EngineAssert($oneSidedAfter['updated_at'] === $oneSidedBefore['updated_at'], $label . ' preserves updated_at for a one-sided repair.');
        }

        $appDb->createCommand()->delete('report_templates', ['slug' => 'item-count-by-material-and-campus'])->execute();
        rpt044EngineAssert(rpt044EngineRunMigration($appDb, $migrationPath) === 0, $label . ' tolerates a missing report row.');
        $appDb->close();
        $appDb = null;
    } catch (Throwable $error) {
        $engineFailures[] = $label . ': ' . get_class($error) . ': ' . $error->getMessage();
    } finally {
        if ($appDb !== null) $appDb->close();
        if ($admin !== null) {
            try { $admin->createCommand("DROP USER IF EXISTS '" . $appUser . "'@'%'")->execute(); } catch (Throwable $ignored) {}
            try { $admin->createCommand('DROP DATABASE IF EXISTS `' . $schema . '`')->execute(); } catch (Throwable $ignored) {}
            $admin->close();
        }
    }
}
if (!empty($engineFailures)) {
    foreach ($engineFailures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
    exit(1);
}
if (!empty($configuredEngines)) {
    fwrite(STDOUT, 'PASS: RPT-044 migration engine checks on ' . implode(', ', array_keys($configuredEngines)) . ".\n");
}
