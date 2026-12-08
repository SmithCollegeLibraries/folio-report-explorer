<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/MigrationService.php';
require_once __DIR__ . '/support/ItemCountCampusReportFixture.php';
require_once __DIR__ . '/support/ItemCountCampusMigrationRunFixture.php';
require_once __DIR__ . '/../commands/MigrationController.php';

class CapturingMigrationController extends app\commands\MigrationController
{
    public $output = '';
    public $errorOutput = '';

    public function stdout($string)
    {
        $this->output .= $string;
        return strlen($string);
    }

    public function stderr($string)
    {
        $this->errorOutput .= $string;
        return strlen($string);
    }
}

function migrationControllerAssert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$directory = sys_get_temp_dir() . '/migration-controller-' . bin2hex(random_bytes(5));
mkdir($directory);
$earlierPath = $directory . '/002_earlier.sql';
$campusPath = $directory . '/076_item_count_campus_table.sql';
file_put_contents($earlierPath, 'SELECT 1;');
file_put_contents($campusPath, (string)file_get_contents(__DIR__ . '/../../mysql/migrations/076_item_count_campus_table.sql'));

$report = [
    'slug' => 'item-count-by-material-and-campus',
    'sql_template' => 'SELECT name FROM "inventory"."loc-campus__t"',
    'parameters' => json_encode([]),
];
$db = new Rpt044RunDatabase($report);
$db->ledger[] = [
    'filename' => basename($earlierPath), 'checksum' => hash_file('sha256', $earlierPath), 'execution_ms' => 0,
];
$application = new stdClass();
$application->db = $db;
Yii::$app = $application;

$controller = (new ReflectionClass(CapturingMigrationController::class))->newInstanceWithoutConstructor();
$controller->path = $directory;
$exitCode = $controller->actionRun();
$expectedWarning = 'WARNING: Report slug item-count-by-material-and-campus still references loc-campus__t in sql_template; owner repair needed.' . "\n";

migrationControllerAssert($exitCode === yii\console\ExitCode::OK, 'A pending 076 warning keeps the migration run exit code successful.');
migrationControllerAssert($controller->errorOutput === $expectedWarning, 'The controller prints the pending 076 warning to stderr.');

unlink($earlierPath);
unlink($campusPath);
rmdir($directory);

fwrite(STDOUT, "Migration controller pending warning test passed\n");
