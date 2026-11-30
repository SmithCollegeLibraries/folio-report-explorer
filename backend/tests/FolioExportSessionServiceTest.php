<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\services\FolioExportSessionService;
use yii\console\Application;
use yii\db\Connection;

class FolioExportPolicyPdo extends PDO
{
    #[ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        if (preg_match('/^\s*(INSERT|UPDATE|DELETE|TRUNCATE)\b/i', $query)) {
            $readOnly = (int) $this->query('PRAGMA query_only')->fetchColumn() === 1;
            if ($readOnly) {
                throw new PDOException('write rejected by read-only session state');
            }
        }
        return parent::prepare($query, $options);
    }
}

class FolioExportPolicyConnection extends Connection
{
    protected function createPdoInstance()
    {
        return new FolioExportPolicyPdo('sqlite::memory:');
    }

    public function createCommand($sql = null, $params = [])
    {
        if ($sql === 'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY') {
            return parent::createCommand('PRAGMA query_only = ON');
        }
        if (is_string($sql) && strpos($sql, 'SET statement_timeout = ') === 0) {
            return parent::createCommand('SELECT 1');
        }
        if (is_string($sql) && strpos($sql, "SELECT set_config('application_name'") === 0) {
            return parent::createCommand('SELECT 1');
        }
        return parent::createCommand($sql, $params);
    }
}

function folioExportSessionAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

new Application([
    'id' => 'folio-export-session-service-test',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'app\\commands',
    'components' => [
        'db' => ['class' => Connection::class, 'dsn' => 'sqlite::memory:'],
        'folioDb' => ['class' => FolioExportPolicyConnection::class, 'dsn' => 'sqlite::memory:'],
    ],
    'params' => ['queryTimeoutMs' => 30000],
]);

Yii::$app->folioDb->createCommand('CREATE TABLE write_guard (id INTEGER PRIMARY KEY)')->execute();
$pdo = Yii::$app->folioDb->getMasterPdo();
$pdo->query('SELECT 1');
FolioExportSessionService::configure(Yii::$app->folioDb, 'synthetic-session');

try {
    $pdo->prepare('INSERT INTO write_guard (id) VALUES (1)');
    fwrite(STDERR, "FAIL: The export session accepted an INSERT after read-only mode was configured.\n");
    exit(1);
} catch (PDOException $exception) {
    folioExportSessionAssertSame('write rejected by read-only session state', $exception->getMessage(), 'The fake must enforce the session barrier.');
}

fwrite(STDOUT, "Folio export session service test passed\n");
