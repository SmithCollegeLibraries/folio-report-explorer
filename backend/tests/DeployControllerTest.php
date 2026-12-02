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

function deployControllerInsert($id, $status, $startedAt)
{
    Yii::$app->db->createCommand()->insert('query_jobs', [
        'id' => $id,
        'status' => $status,
        'started_at' => $startedAt,
    ])->execute();
}

$db = Yii::$app->db;
$db->createCommand('CREATE TABLE query_jobs (id VARCHAR(36) PRIMARY KEY, status VARCHAR(20), started_at DATETIME NULL)')->execute();
deployControllerInsert('active-running', 'running', date('Y-m-d H:i:s', time() - 600));
deployControllerInsert('active-cancelling', 'cancelling', date('Y-m-d H:i:s', time() - 600));
deployControllerInsert('stale-running', 'running', date('Y-m-d H:i:s', time() - 10800));
deployControllerInsert('completed', 'completed', date('Y-m-d H:i:s', time() - 600));
deployControllerInsert('pending', 'pending', null);

$controller = new CapturingDeployController('deploy', Yii::$app);
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 1, 'Recent running and cancelling jobs should return exit code 1.');
deployControllerAssert(strpos($controller->output, "Active jobs: 2\n") !== false, 'The command should report two active jobs.');
deployControllerAssert(strpos($controller->output, 'Active job IDs: active-cancelling, active-running') !== false, 'The command should print active job ids.');
deployControllerAssert(
    strpos($controller->output, "Stale running jobs (older than 2 hours, not counted): 1\n") !== false,
    'The command should report stale running jobs separately.'
);
deployControllerAssert((int) $db->createCommand('SELECT COUNT(*) FROM query_jobs')->queryScalar() === 5, 'The active job check must not change rows.');

$db->createCommand("DELETE FROM query_jobs WHERE id <> 'stale-running'")->execute();
$controller->output = '';
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 0, 'A stale-only job set should return exit code 0.');
deployControllerAssert(strpos($controller->output, "Active jobs: 0\n") !== false, 'The command should report zero active jobs.');
deployControllerAssert(
    strpos($controller->output, 'Stale running jobs (older than 2 hours, not counted): 1') !== false,
    'The stale-only job should be reported without counting as active.'
);

$db->createCommand('DROP TABLE query_jobs')->execute();
$controller->output = '';
$result = $controller->actionActiveJobs();
deployControllerAssert($result === 2, 'A missing query_jobs table should return exit code 2.');
deployControllerAssert(strpos($controller->errorOutput, 'Could not check active jobs.') !== false, 'A query error should report that the check failed.');

fwrite(STDOUT, "Deploy controller test passed\n");
