<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

function dbConfigJsonAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function dbConfigJsonLoadColumn($schema, array $columnInfo)
{
    $method = new ReflectionMethod($schema, 'loadColumnSchema');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($schema, $columnInfo);
}

$columnInfo = [
    'field' => 'payload',
    'type' => 'json',
    'null' => 'YES',
    'key' => '',
    'extra' => '',
    'comment' => '',
    'default' => null,
];
$json = '{"a":1}';
$config = require __DIR__ . '/../config/db.php';
$db = Yii::createObject($config);
$schema = $db->getSchema();
$column = dbConfigJsonLoadColumn($schema, $columnInfo);

dbConfigJsonAssertSame(false, $db->getIsActive(), 'Loading the MySQL schema must not open the connection.');
dbConfigJsonAssertSame($json, $column->dbTypecast($json), 'Configured JSON values remain encoded strings when written.');
dbConfigJsonAssertSame($json, $column->phpTypecast($json), 'Configured JSON values remain encoded strings when read.');
dbConfigJsonAssertSame(false, $db->getIsActive(), 'JSON typecasts must not open the connection.');

unset($config['schemaMap']);
$defaultDb = Yii::createObject($config);
$defaultSchema = $defaultDb->getSchema();
$defaultColumn = dbConfigJsonLoadColumn($defaultSchema, $columnInfo);

dbConfigJsonAssertSame(false, $defaultDb->getIsActive(), 'Loading the default MySQL schema must not open the connection.');
dbConfigJsonAssertSame(true, $defaultColumn->dbTypecast($json) instanceof yii\db\JsonExpression, 'Default MySQL JSON writes use JsonExpression.');
dbConfigJsonAssertSame(['a' => 1], $defaultColumn->phpTypecast($json), 'Default MySQL JSON reads decode to an array.');
dbConfigJsonAssertSame(false, $defaultDb->getIsActive(), 'Default JSON typecasts must not open the connection.');

echo "OK: MySQL JSON column config matches MariaDB string behavior without opening a connection.\n";
