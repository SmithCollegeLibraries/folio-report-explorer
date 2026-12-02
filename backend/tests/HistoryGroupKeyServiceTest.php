<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/HistoryGroupKeyService.php';

use app\models\ReportTemplate;
use app\services\HistoryGroupKeyService;
use yii\web\Application;

new Application([
    'id' => 'history-group-key-test',
    'basePath' => dirname(__DIR__),
    'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
    ],
]);

Yii::$app->db->createCommand(<<<'SQL'
CREATE TABLE report_templates (
    id INTEGER PRIMARY KEY,
    name TEXT,
    sql_template TEXT,
    parameters TEXT,
    default_limit INTEGER
)
SQL
)->execute();

Yii::$app->db->createCommand(<<<'SQL'
CREATE TABLE query_jobs (
    id TEXT PRIMARY KEY,
    user_id INTEGER NULL,
    history_group_key CHAR(40) NULL
)
SQL
)->execute();

$failures = [];

function historyGroupKeyAssertSame($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true));
    }
}

function historyGroupKeyCase($name, $callback)
{
    global $failures;
    try {
        $callback();
        fwrite(STDOUT, 'PASS: ' . $name . "\n");
    } catch (Throwable $error) {
        $failures[] = $name;
        fwrite(STDERR, 'FAIL: ' . $name . ': ' . $error->getMessage() . "\n");
    }
}

function historyGroupKeyReport(array $parameterDefinitions)
{
    $report = new ReportTemplate();
    $report->sql_template = 'SELECT :term';
    $report->parameters = json_encode($parameterDefinitions);
    $report->default_limit = 100;
    return $report;
}

historyGroupKeyCase('omitted optional parameter binds to the same group key as its stored default', function () {
    $report = historyGroupKeyReport([
        ['name' => 'term', 'type' => 'text', 'required' => false, 'default' => 'catalog'],
    ]);
    $omitted = $report->bindParams([])['params'];
    $explicitDefault = $report->bindParams(['term' => 'catalog'])['params'];

    historyGroupKeyAssertSame(
        HistoryGroupKeyService::build(12, $omitted, 'worklist', 'table'),
        HistoryGroupKeyService::build(12, $explicitDefault, 'worklist', 'table'),
        'The group key must use bound values after the report default has been applied.'
    );
});

historyGroupKeyCase('whitespace-different text and different bound values produce different group keys', function () {
    $base = HistoryGroupKeyService::build(12, [':term' => 'catalog'], 'worklist', 'table');
    $whitespaceDifferent = HistoryGroupKeyService::build(12, [':term' => ' catalog '], 'worklist', 'table');
    $differentValue = HistoryGroupKeyService::build(12, [':term' => 'archives'], 'worklist', 'table');

    if ($base === $whitespaceDifferent || $base === $differentValue || $whitespaceDifferent === $differentValue) {
        throw new RuntimeException('Every distinct stored parameter value must produce a distinct key.');
    }
});

historyGroupKeyCase('final output mode and export kind participate in the group key', function () {
    $forcedFile = HistoryGroupKeyService::build(12, [':term' => 'catalog'], 'identifier', 'file');
    $tableWorklist = HistoryGroupKeyService::build(12, [':term' => 'catalog'], 'worklist', 'table');
    $fileWorklist = HistoryGroupKeyService::build(12, [':term' => 'catalog'], 'worklist', 'file');

    if ($forcedFile === $tableWorklist || $forcedFile === $fileWorklist || $fileWorklist === $tableWorklist) {
        throw new RuntimeException('Export kind and the final stored output mode must both distinguish keys.');
    }
});

historyGroupKeyCase('question normalization removes only the specified leading filler and punctuation', function () {
    $cases = [
        ['Please show me the reference books?', 'reference books'],
        ['Can you tell me the Reference  books!', 'reference books'],
        ['could you give me a report', 'report'],
        ['would you show an item', 'item'],
        ['please show a result', 'result'],
        ['please find please the results', 'find the results'],
        ['class a items in me', 'class a items in me'],
        ['keep the a and me', 'keep the a and me'],
        ["reference\u{00A0}books", 'reference books'],
        ['3.5 1,000 10:30 books.', '3.5 1,000 10:30 books'],
        ['٣.٥ ١,٠٠٠ ١٠:٣٠', '٣.٥ ١,٠٠٠ ١٠:٣٠'],
        ["can't can’t stop", 'cant cant stop'],
        ['“find”; (books) [and] {journals} ¿now¡', 'find books and journals now'],
        ['loans > 10 < 11 = $2 + 3 - 4 % 5 / # *', 'loans > 10 < 11 = $2 + 3 - 4 % 5 / # *'],
        ['LC class A', 'lc class a'],
        ['MARC 998$a', 'marc 998$a'],
    ];
    foreach ($cases as $case) {
        historyGroupKeyAssertSame($case[1], HistoryGroupKeyService::normalizeQuestion($case[0]), 'Normalize: ' . $case[0]);
    }

    if (HistoryGroupKeyService::buildForQuestion('loans > 10', 'folio', '') === HistoryGroupKeyService::buildForQuestion('loans < 10', 'folio', '')) {
        throw new RuntimeException('Comparison operators must distinguish question keys.');
    }
    if (HistoryGroupKeyService::buildForQuestion('book', 'folio', '') === HistoryGroupKeyService::buildForQuestion('books', 'folio', '')) {
        throw new RuntimeException('Question words must not be stemmed.');
    }
    if (class_exists('Normalizer')) {
        historyGroupKeyAssertSame(
            HistoryGroupKeyService::buildForQuestion("cafe\u{0301}", 'folio', ''),
            HistoryGroupKeyService::buildForQuestion('café', 'folio', ''),
            'NFC-equivalent questions should have equal keys.'
        );
    } else {
        fwrite(STDOUT, "SKIP: NFC equivalence requires intl Normalizer.\n");
    }
    historyGroupKeyAssertSame('café', HistoryGroupKeyService::normalizeQuestion('CAFÉ'), 'Question case folds with UTF-8 lowercase.');
});

historyGroupKeyCase('empty and invalid questions produce no group key', function () {
    historyGroupKeyAssertSame('', HistoryGroupKeyService::normalizeQuestion("bad\xFFutf8"), 'Invalid UTF-8 normalizes to empty.');
    historyGroupKeyAssertSame(null, HistoryGroupKeyService::buildForQuestion("bad\xFFutf8", 'folio', null), 'Invalid UTF-8 has no key.');
    historyGroupKeyAssertSame(null, HistoryGroupKeyService::buildForQuestion('show me', 'folio', null), 'A question reduced to no tokens has no key.');
});

historyGroupKeyCase('question keys include normalized source and campus with a stable digest', function () {
    $defaultSource = HistoryGroupKeyService::buildForQuestion('café/books', null, null);
    historyGroupKeyAssertSame($defaultSource, HistoryGroupKeyService::buildForQuestion('café/books', '', null), 'Empty source defaults to folio.');
    historyGroupKeyAssertSame($defaultSource, HistoryGroupKeyService::buildForQuestion('café/books', 'FOLIO', null), 'FOLIO source folds to folio.');
    historyGroupKeyAssertSame('be587d0977cc35f078fbd22f737fb1dc3c5cd7b7', $defaultSource, 'The key hashes kind, question, source, and campus.');

    historyGroupKeyAssertSame(
        HistoryGroupKeyService::buildForQuestion('books', 'local', 'Smith College'),
        HistoryGroupKeyService::buildForQuestion('books', 'LOCAL', ' smith college '),
        'Source and campus surrounding whitespace and case are normalized.'
    );
    if (HistoryGroupKeyService::buildForQuestion('books', 'local', '') === HistoryGroupKeyService::buildForQuestion('books', 'composite', '')) {
        throw new RuntimeException('Local and composite must remain distinct data sources.');
    }
    foreach (['local', 'composite'] as $source) {
        if (HistoryGroupKeyService::buildForQuestion('books', $source, '') === $defaultSource) {
            throw new RuntimeException($source . ' must remain distinct from folio.');
        }
    }
    if (HistoryGroupKeyService::buildForQuestion('books', 'folio', 'Smith College') === $defaultSource) {
        throw new RuntimeException('A campus must distinguish its key from All Colleges.');
    }
});

historyGroupKeyCase('group id is owner-specific and remains stable after its representative is deleted', function () {
    $key = HistoryGroupKeyService::build(12, [':term' => 'catalog'], 'worklist', 'table');
    $firstGroupId = HistoryGroupKeyService::groupId(7, $key);
    $sameOwnerGroupId = HistoryGroupKeyService::groupId(7, $key);
    $otherOwnerGroupId = HistoryGroupKeyService::groupId(8, $key);

    Yii::$app->db->createCommand()->insert('query_jobs', [
        'id' => 'representative', 'user_id' => 7, 'history_group_key' => $key,
    ])->execute();
    Yii::$app->db->createCommand()->insert('query_jobs', [
        'id' => 'remaining-member', 'user_id' => 7, 'history_group_key' => $key,
    ])->execute();
    Yii::$app->db->createCommand()->delete('query_jobs', ['id' => 'representative'])->execute();

    historyGroupKeyAssertSame($firstGroupId, $sameOwnerGroupId, 'An owner and key identify one stable group.');
    historyGroupKeyAssertSame(
        $firstGroupId,
        HistoryGroupKeyService::groupId(7, Yii::$app->db->createCommand(
            'SELECT history_group_key FROM query_jobs WHERE id = :id',
            [':id' => 'remaining-member']
        )->queryScalar()),
        'Deleting the representative must not change the owner-key group identity.'
    );
    if ($firstGroupId === $otherOwnerGroupId) {
        throw new RuntimeException('Identical keys owned by different users must have different group ids.');
    }
});

fwrite(STDOUT, count($failures) . " history group key case(s) failed.\n");
exit($failures === [] ? 0 : 1);
