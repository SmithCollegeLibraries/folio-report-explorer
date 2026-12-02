<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\commands\DeployController;
use yii\console\Application;

class CapturingDeployController extends DeployController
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

new Application([
    'id' => 'deploy-controller-test',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'app\\commands',
    'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
    ],
]);
Yii::$app->errorHandler->unregister();

function deployControllerAssert($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function deployControllerInsert($id, $status, $startedAt, $createdAt)
{
    Yii::$app->db->createCommand()->insert('query_jobs', [
        'id' => $id,
        'status' => $status,
        'started_at' => $startedAt,
        'created_at' => $createdAt,
    ])->execute();
}

$db = Yii::$app->db;
$db->createCommand('CREATE TABLE query_jobs (id VARCHAR(36) PRIMARY KEY, status VARCHAR(20), started_at DATETIME NULL, created_at DATETIME NOT NULL)')->execute();
$now = time();
$recent = date('Y-m-d H:i:s', $now - 600);
$old = date('Y-m-d H:i:s', $now - 10800);
deployControllerInsert('active-running', 'running', $recent, $recent);
deployControllerInsert('active-cancelling', 'cancelling', $recent, $recent);
deployControllerInsert('stale-running', 'running', $old, $old);
deployControllerInsert('stale-cancelling', 'cancelling', $old, $old);
deployControllerInsert('completed', 'completed', $recent, $recent);
deployControllerInsert('active-pending', 'pending', null, $recent);
deployControllerInsert('active-pending-export', 'pending_export', null, $recent);
deployControllerInsert('stale-pending', 'pending', null, $old);

$controller = new CapturingDeployController('deploy', Yii::$app);
$before = $db->createCommand('SELECT id, status, started_at, created_at FROM query_jobs ORDER BY id')->queryAll();
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 3, 'Recent running, cancelling, pending, and pending_export jobs should return exit code 3.');
deployControllerAssert(strpos($controller->output, "Active jobs: 4\n") !== false, 'The command should report four active jobs.');
$idStart = strpos($controller->output, 'Active job IDs: ');
$idLine = substr($controller->output, $idStart + strlen('Active job IDs: '));
$actualIds = explode(', ', substr($idLine, 0, strpos($idLine, "\n")));
sort($actualIds);
$expectedIds = ['active-cancelling', 'active-pending', 'active-pending-export', 'active-running'];
sort($expectedIds);
deployControllerAssert($actualIds === $expectedIds, 'The command should report the active job ids as a set.');
deployControllerAssert(
    strpos($controller->output, "Stale running/cancelling jobs (older than 2 hours, not counted): 2\n") !== false,
    'The command should report stale running and cancelling jobs separately.'
);
deployControllerAssert(
    $before === $db->createCommand('SELECT id, status, started_at, created_at FROM query_jobs ORDER BY id')->queryAll(),
    'The active job check must leave every fixture row unchanged.'
);

$db->createCommand("DELETE FROM query_jobs WHERE id NOT IN ('stale-running', 'stale-cancelling', 'stale-pending')")->execute();
$controller->output = '';
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 0, 'A stale-only job set should return exit code 0.');
deployControllerAssert(strpos($controller->output, "Active jobs: 0\n") !== false, 'The command should report zero active jobs.');
deployControllerAssert(
    strpos($controller->output, 'Stale running/cancelling jobs (older than 2 hours, not counted): 2') !== false,
    'Stale running and cancelling rows are counted while a stale pending row is not.'
);

$db->createCommand('DROP TABLE query_jobs')->execute();
$controller->output = '';
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 2, 'A missing query_jobs table should return exit code 2.');
deployControllerAssert(strpos($controller->errorOutput, 'Could not check active jobs.') !== false, 'A query error should report that the check failed.');

fwrite(STDOUT, "Deploy controller test passed\n");
