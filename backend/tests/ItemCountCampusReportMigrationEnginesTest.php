<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/MigrationService.php';
require_once __DIR__ . '/support/ItemCountCampusReportFixture.php';

$migrationPath = __DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql';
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
    $databaseConfig = require __DIR__ . '/../config/db.php';
    $db = new yii\db\Connection([
        'dsn' => $dsn, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4',
        'schemaMap' => $databaseConfig['schemaMap'],
    ]);
    $db->open();
    return $db;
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

function rpt044NormalizeJson($value)
{
    if (!is_array($value)) return $value;
    foreach ($value as $key => $child) $value[$key] = rpt044NormalizeJson($child);
    if (array_keys($value) !== range(0, count($value) - 1)) ksort($value);
    return $value;
}

function rpt044EngineMigrationAppearsApplied($db): bool
{
    $recognition = new ReflectionMethod(app\services\MigrationService::class, 'migrationAppearsApplied');
    if (PHP_VERSION_ID < 80100) $recognition->setAccessible(true);
    return $recognition->invoke(null, $db, '076_item_count_campus_table.sql');
}

$engineFailures = [];
foreach ($configuredEngines as $label => $config) {
    $admin = null;
    $appDb = null;
    $schemaCreated = false;
    $userCreated = false;
    $schema = 'rpt044_' . bin2hex(random_bytes(6));
    $appUser = 'rpt044_' . bin2hex(random_bytes(5));
    $appPassword = bin2hex(random_bytes(16));
    try {
        rpt044EngineAssert(preg_match('/(?:^|[;:])dbname=/i', (string)$config['dsn']) !== 1, $label . ' admin DSN must omit dbname.');
        $admin = rpt044EngineConnection((string)$config['dsn'], (string)$config['user'], (string)$config['password']);
        $version = (string)$admin->createCommand('SELECT VERSION()')->queryScalar();
        rpt044EngineAssert($label === 'MySQL 8'
            ? preg_match('/^8\./', $version) === 1 && stripos($version, 'MariaDB') === false
            : preg_match('/^10\.3\./', $version) === 1 && stripos($version, 'MariaDB') !== false,
            $label . ' connection reported unexpected server version: ' . $version);
        $admin->createCommand('CREATE DATABASE `' . $schema . '` CHARACTER SET utf8mb4')->execute();
        $schemaCreated = true;
        $admin->createCommand("CREATE USER '" . $appUser . "'@'%' IDENTIFIED BY '" . $appPassword . "'")->execute();
        $userCreated = true;
        $admin->createCommand('GRANT SELECT, INSERT, UPDATE, DELETE ON `' . $schema . '`.* TO ' . "'" . $appUser . "'@'%'")->execute();
        $appDb = rpt044EngineConnection(rtrim((string)$config['dsn'], ';') . ';dbname=' . $schema, $appUser, $appPassword);
        $admin->createCommand('CREATE TABLE `' . $schema . '`.report_templates ('
            . 'id INT NOT NULL PRIMARY KEY, slug VARCHAR(150) NOT NULL UNIQUE, name VARCHAR(255) NOT NULL, '
            . 'description TEXT NOT NULL, category VARCHAR(80) NOT NULL, sql_template LONGTEXT NOT NULL, '
            . 'parameters JSON NOT NULL, default_limit INT NOT NULL, is_active TINYINT NOT NULL, '
            . 'created_by VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, '
            . 'updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();

        $campusOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory."loc-campus__t" ORDER BY name';
        $seedParameters = rpt044ExpectedParameters($campusOptions);
        $report10 = [
            'id' => 10, 'slug' => 'item-count-by-material-and-campus',
            'name' => 'Item Count by Material Type and Campus',
            'description' => 'Counts items grouped by material type and campus. Select a campus or filter by material type.',
            'category' => 'inventory', 'sql_template' => rpt044ExpectedSql(true),
            'parameters' => json_encode($seedParameters), 'default_limit' => 10000,
            'is_active' => 1, 'created_by' => 'manual', 'created_at' => '2026-02-17 21:14:55',
            'updated_at' => '2026-02-17 21:44:10',
        ];
        rpt044EngineInsert($appDb, $report10);
        $before = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $beforeParameters = json_decode($before['parameters'], true);
        rpt044EngineAssert(strpos($before['sql_template'], 'loc-campus__t') !== false
            && $beforeParameters[1]['options_sql'] === $campusOptions, $label . ' fixture begins with both 945f431 references.');
        rpt044EngineAssert(!rpt044EngineMigrationAppearsApplied($appDb), $label . ' recognizes the stale seed row as unapplied before migration 076.');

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
        rpt044EngineAssert(rpt044NormalizeJson($fixedParameters) === rpt044NormalizeJson($expectedParameters), $label . ' changes only campusName.options_sql and preserves other parameters.');
        rpt044EngineAssert((int)$appDb->createCommand("SELECT JSON_VALID(parameters) FROM report_templates WHERE slug = 'item-count-by-material-and-campus'")->queryScalar() === 1, $label . ' keeps parameters valid JSON.');
        foreach (['id', 'slug', 'name', 'description', 'category', 'default_limit', 'is_active', 'created_by', 'created_at', 'updated_at'] as $column) {
            rpt044EngineAssert($fixed[$column] === $currentBefore[$column], $label . ' preserves report column ' . $column . '.');
        }
        $otherAfter = rpt044EngineFetch($appDb, 'rpt044-unrelated-report');
        $otherBefore['parameters'] = rpt044NormalizeJson(json_decode($otherBefore['parameters'], true));
        $otherAfter['parameters'] = rpt044NormalizeJson(json_decode($otherAfter['parameters'], true));
        rpt044EngineAssert($otherAfter === $otherBefore, $label . ' leaves another report containing the old name untouched.');
        rpt044EngineAssert(rpt044EngineMigrationAppearsApplied($appDb), $label . ' recognizes the repaired report after migration 076.');
        $secondRun = rpt044EngineRunMigration($appDb, $migrationPath);
        rpt044EngineAssert($secondRun === 0, $label . ' changes zero rows on a second run.');

        foreach ([
            ['sql' => false, 'options' => true, 'expected' => 1],
            ['sql' => true, 'options' => false, 'expected' => 1],
        ] as $case) {
            $caseParameters = rpt044EngineParameters($case['options'], true);
            $appDb->createCommand()->update('report_templates', [
                'sql_template' => rpt044ExpectedSql($case['sql']), 'parameters' => json_encode($caseParameters),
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

        $uppercaseOptions = str_replace('inventory."loc-campus__t"', 'INVENTORY."loc-campus__t"', $campusOptions);
        $uppercaseParameters = rpt044ExpectedParameters($uppercaseOptions);
        $uppercaseSql = str_replace('inventory."loc-campus__t"', 'INVENTORY."loc-campus__t"', rpt044ExpectedSql(true));
        $appDb->createCommand()->update('report_templates', [
            'sql_template' => $uppercaseSql, 'parameters' => json_encode($uppercaseParameters),
            'updated_at' => $report10['updated_at'],
        ], ['slug' => 'item-count-by-material-and-campus'])->execute();
        $uppercaseBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $uppercaseChanged = rpt044EngineRunMigration($appDb, $migrationPath);
        $uppercaseAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        rpt044EngineAssert($uppercaseChanged === 0, $label . ' does not write when the old reference differs by schema-name case.');
        rpt044EngineAssert($uppercaseAfter['sql_template'] === $uppercaseBefore['sql_template']
            && $uppercaseAfter['parameters'] === $uppercaseBefore['parameters'], $label . ' preserves both uppercase stored references.');
        rpt044EngineAssert($uppercaseAfter['updated_at'] === $uppercaseBefore['updated_at'], $label . ' preserves updated_at for uppercase references.');

        $emojiOptions = 'SELECT DISTINCT name AS value, name AS label FROM inventory."loc-campus__t" WHERE name = \'📚\' ORDER BY name';
        $emojiParameters = rpt044ExpectedParameters($emojiOptions);
        $appDb->createCommand()->update('report_templates', [
            'sql_template' => rpt044ExpectedSql(), 'parameters' => json_encode($emojiParameters),
            'updated_at' => $report10['updated_at'],
        ], ['slug' => 'item-count-by-material-and-campus'])->execute();
        $emojiBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        rpt044EngineRunMigration($appDb, $migrationPath);
        $emojiAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $emojiActual = json_decode($emojiAfter['parameters'], true)[1]['options_sql'];
        $emojiRepaired = str_replace('inventory."loc-campus__t"', 'inventory.loccampus__t', $emojiOptions);
        if ($label === 'MySQL 8') {
            rpt044EngineAssert($emojiActual === $emojiRepaired, 'MySQL 8 repairs the complete emoji option string exactly.');
        } else {
            rpt044EngineAssert(in_array($emojiActual, [$emojiOptions, $emojiRepaired], true), 'MariaDB 10.3 either skips or exactly repairs the complete emoji option string.');
        }
        rpt044EngineAssert($emojiAfter['updated_at'] === $emojiBefore['updated_at'], $label . ' preserves updated_at for the emoji repair or skip.');
        rpt044EngineAssert(rpt044EngineMigrationAppearsApplied($appDb) === ($emojiActual === $emojiRepaired), $label . ' recognition matches whether the emoji option was repaired.');

        $decoyParameters = $unrelated;
        array_unshift($decoyParameters, ['name' => 'campusname', 'options_sql' => 'inventory."loc-campus__t"']);
        $appDb->createCommand()->update('report_templates', [
            'sql_template' => rpt044ExpectedSql(), 'parameters' => json_encode($decoyParameters),
            'updated_at' => $report10['updated_at'],
        ], ['slug' => 'item-count-by-material-and-campus'])->execute();
        $decoyBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        rpt044EngineRunMigration($appDb, $migrationPath);
        $decoyRowAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $decoyAfter = json_decode($decoyRowAfter['parameters'], true);
        rpt044EngineAssert(rpt044NormalizeJson($decoyAfter) === rpt044NormalizeJson($decoyParameters), $label . ' leaves a case-sensitive campusname decoy and campusName data intact.');
        rpt044EngineAssert($decoyRowAfter['updated_at'] === $decoyBefore['updated_at'], $label . ' preserves updated_at when a case-variant decoy skips the parameter update.');
        rpt044EngineAssert(!rpt044EngineMigrationAppearsApplied($appDb), $label . ' reports the stale target option after skipping the decoy fixture.');

        $duplicateParameters = rpt044ExpectedParameters($campusOptions);
        $duplicateParameters[] = ['name' => 'campusName', 'options_sql' => 'inventory."loc-campus__t"'];
        $appDb->createCommand()->update('report_templates', [
            'sql_template' => rpt044ExpectedSql(), 'parameters' => json_encode($duplicateParameters),
            'updated_at' => $report10['updated_at'],
        ], ['slug' => 'item-count-by-material-and-campus'])->execute();
        $duplicateBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        rpt044EngineRunMigration($appDb, $migrationPath);
        $duplicateRowAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
        $duplicateAfter = json_decode($duplicateRowAfter['parameters'], true);
        rpt044EngineAssert(rpt044NormalizeJson($duplicateAfter) === rpt044NormalizeJson($duplicateParameters), $label . ' leaves duplicate campusName parameters intact.');
        rpt044EngineAssert($duplicateRowAfter['updated_at'] === $duplicateBefore['updated_at'], $label . ' preserves updated_at when duplicate parameters skip the update.');
        rpt044EngineAssert(!rpt044EngineMigrationAppearsApplied($appDb), $label . ' reports duplicate stale campusName options as unapplied.');

        foreach ([
            'array-valued' => ['campusName'],
            'object-valued' => ['variant' => 'campusName'],
            'nested-array-valued' => [['campusName']],
        ] as $nameShape => $name) {
            $nestedNameParameters = [['name' => $name, 'options_sql' => $campusOptions]];
            $appDb->createCommand()->update('report_templates', [
                'sql_template' => rpt044ExpectedSql(), 'parameters' => json_encode($nestedNameParameters),
                'updated_at' => $report10['updated_at'],
            ], ['slug' => 'item-count-by-material-and-campus'])->execute();
            $nestedNameBefore = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
            $nestedNameChanged = rpt044EngineRunMigration($appDb, $migrationPath);
            $nestedNameAfter = rpt044EngineFetch($appDb, 'item-count-by-material-and-campus');
            $beforeOtherFields = $nestedNameBefore;
            $afterOtherFields = $nestedNameAfter;
            unset($beforeOtherFields['parameters'], $afterOtherFields['parameters']);
            rpt044EngineAssert($nestedNameChanged === 0, $label . " skips the {$nameShape} JSON name path.");
            rpt044EngineAssert(json_decode($nestedNameAfter['parameters'], true) === $nestedNameParameters, $label . " leaves the {$nameShape} name row unchanged.");
            rpt044EngineAssert($nestedNameAfter['parameters'] === $nestedNameBefore['parameters']
                && $afterOtherFields === $beforeOtherFields, $label . " preserves the entire row for the {$nameShape} name.");
            rpt044EngineAssert(!rpt044EngineMigrationAppearsApplied($appDb), $label . " recognizes the stale option under the {$nameShape} name as unapplied.");
            $nestedNameWarning = app\services\ItemCountCampusMigrationRecognitionService::warningIfUnapplied($appDb);
            rpt044EngineAssert(strpos((string)$nestedNameWarning, 'campusName.options_sql') !== false, $label . " warns for the {$nameShape} name path.");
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
            if ($userCreated) {
                try { $admin->createCommand("DROP USER '" . $appUser . "'@'%'")->execute(); }
                catch (Throwable $error) { $engineFailures[] = $label . ' failed to drop its created test user: ' . $error->getMessage(); }
            }
            if ($schemaCreated) {
                try { $admin->createCommand('DROP DATABASE `' . $schema . '`')->execute(); }
                catch (Throwable $error) { $engineFailures[] = $label . ' failed to drop its created test schema: ' . $error->getMessage(); }
            }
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
