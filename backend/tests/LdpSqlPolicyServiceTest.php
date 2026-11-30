<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\exceptions\PolicyViolationException;
use app\services\DatabaseRetryService;
use app\services\LdpSqlPolicyService;

function ldpSqlPolicyAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

if (!class_exists(LdpSqlPolicyService::class)) {
    fwrite(STDERR, "FAIL: LdpSqlPolicyService is missing.\n");
    exit(1);
}

foreach ([
    'multiple statements' => 'SELECT 1; SELECT 2',
    'write keyword' => 'DELETE FROM inventory.item__t',
    'excluded table' => 'SELECT "marker SQLSTATE[08006]" FROM users.users__t',
] as $case => $sql) {
    try {
        LdpSqlPolicyService::validate($sql);
        fwrite(STDERR, "FAIL: {$case} should be rejected.\n");
        exit(1);
    } catch (PolicyViolationException $exception) {
        ldpSqlPolicyAssertSame(
            'This query is blocked by reporting data policy.',
            $exception->getMessage(),
            $case . ' uses the fixed public message.'
        );
        ldpSqlPolicyAssertSame(null, $exception->getPrevious(), $case . ' does not retain potentially sensitive validator text.');
        ldpSqlPolicyAssertSame(false, DatabaseRetryService::isTransientConnectionError($exception), $case . ' does not trigger reconnect retry.');
    }
}

foreach ([
    ['blocked source SQL', 'DELETE FROM inventory.item__t', 'SELECT 1'],
    ['blocked export SQL', 'SELECT 1', 'SELECT 1; DELETE FROM inventory.item__t'],
] as $case) {
    try {
        LdpSqlPolicyService::validateExportSql($case[1], $case[2]);
        fwrite(STDERR, "FAIL: {$case[0]} should be rejected.\n");
        exit(1);
    } catch (PolicyViolationException $exception) {
        ldpSqlPolicyAssertSame('This query is blocked by reporting data policy.', $exception->getMessage(), $case[0] . ' uses the fixed message.');
    }
}

LdpSqlPolicyService::validate('SELECT 1 AS value');
fwrite(STDOUT, "LDP SQL policy service test passed\n");
