<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\commands\HistoryGroupController;
use app\controllers\FolioQueryController;
use app\models\QueryJob;
use app\services\HistoryGroupKeyService;
use yii\console\Application;
use yii\db\Connection;

class HistoryGroupBackfillTestConnection extends Connection
{
    public $statements = [];
    public $failUpdateId = null;

    public function createCommand($sql = null, $params = [])
    {
        if (is_string($sql)) {
            $this->statements[] = [$sql, $params];
            if ($sql === 'UPDATE query_jobs SET history_group_key = :key WHERE id = :id AND history_group_key IS NULL'
                && ($params[':id'] ?? null) === $this->failUpdateId) {
                $this->failUpdateId = null;
                throw new PDOException('synthetic update failure');
            }
        }
        return parent::createCommand($sql, $params);
    }
}

class CapturingHistoryGroupController extends HistoryGroupController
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

$runtimeRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'history-group-backfill-' . bin2hex(random_bytes(8));
mkdir($runtimeRoot, 0700, true);
register_shutdown_function(static function () use ($runtimeRoot): void {
    if (!is_dir($runtimeRoot)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($runtimeRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($runtimeRoot);
});

new Application([
    'id' => 'history-group-backfill-test',
    'basePath' => dirname(__DIR__),
    'runtimePath' => $runtimeRoot,
    'controllerNamespace' => 'app\\commands',
    'components' => [
        'db' => ['class' => HistoryGroupBackfillTestConnection::class, 'dsn' => 'sqlite::memory:'],
    ],
]);
Yii::$app->errorHandler->unregister();

function historyGroupBackfillAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function historyGroupBackfillTable(bool $withKey): void
{
    $historyGroupKeyColumn = $withKey ? ', history_group_key CHAR(40) NULL' : '';
    Yii::$app->db->createCommand(
        'CREATE TABLE query_jobs (id TEXT PRIMARY KEY, name TEXT, metadata TEXT, data_source TEXT, source TEXT'
        . $historyGroupKeyColumn . ', result_rows TEXT)'
    )->execute();
}

function historyGroupBackfillInsert($id, $source, $name, $metadata, $dataSource = null, $key = null): void
{
    Yii::$app->db->createCommand()->insert('query_jobs', [
        'id' => $id,
        'source' => $source,
        'name' => $name,
        'metadata' => $metadata,
        'data_source' => $dataSource,
        'history_group_key' => $key,
        'result_rows' => str_repeat('x', 10000),
    ])->execute();
}

$controller = new CapturingHistoryGroupController('history-group', Yii::$app);
historyGroupBackfillAssertSame(yii\console\ExitCode::OK, $controller->actionBackfillQuestions(), 'A missing query_jobs table exits successfully.');
historyGroupBackfillAssertSame(true, strpos($controller->output, 'unavailable') !== false, 'A missing query_jobs table prints a message.');

historyGroupBackfillTable(false);
Yii::$app->db->createCommand()->insert('query_jobs', [
    'id' => 'without-key', 'name' => 'Synthetic title', 'metadata' => '{"originalPrompt":"stored question"}',
    'data_source' => 'folio', 'source' => 'nl', 'result_rows' => 'unchanged',
])->execute();
$changesBeforeMissingColumnAction = (int) Yii::$app->db->createCommand('SELECT total_changes()')->queryScalar();
$controller->output = '';
historyGroupBackfillAssertSame(yii\console\ExitCode::OK, $controller->actionBackfillQuestions(), 'A missing history_group_key column exits successfully.');
historyGroupBackfillAssertSame(
    $changesBeforeMissingColumnAction,
    (int) Yii::$app->db->createCommand('SELECT total_changes()')->queryScalar(),
    'A missing history_group_key column makes no database changes.'
);
historyGroupBackfillAssertSame('unchanged', Yii::$app->db->createCommand(
    'SELECT result_rows FROM query_jobs WHERE id = :id', [':id' => 'without-key']
)->queryScalar(), 'A missing history_group_key column leaves existing rows untouched.');

Yii::$app->db->createCommand('DROP TABLE query_jobs')->execute();
historyGroupBackfillTable(true);
$fixtures = [
    ['prompt', 'nl', 'A different saved title', json_encode(['originalPrompt' => 'Please show me the reference books?', 'resolvedContext' => ['campus' => 'Smith College']]), 'folio', null],
    ['original-name', 'nl', 'Another title', json_encode(['originalName' => 'Show counts by year']), null, null],
    ['nl-prompt', 'nl', 'Do not use this name', json_encode(['nlPrompt' => 'Find local acquisitions']), 'local', null],
    ['blank-prompt', 'nl', 'Ignored title', json_encode(['originalPrompt' => "\u{00A0}", 'nlPrompt' => 'Open invoices']), 'folio', null],
    ['double-encoded', 'nl', 'Double encoded title', json_encode(json_encode(['originalPrompt' => 'Count recent requests'])), 'folio', null],
    ['invalid-json', 'nl', 'Meaningful title must not be used', '{invalid', 'folio', null],
    ['no-metadata', 'nl', 'Meaningful title also ignored', null, 'folio', null],
    ['filler-only', 'nl', 'Please show me the', json_encode(['originalPrompt' => 'Please show me the']), 'folio', null],
    ['not-ask', 'report', 'Report title', json_encode(['originalPrompt' => 'Keep me unchanged']), 'folio', null],
    ['already-keyed', 'nl', 'Existing key title', json_encode(['originalPrompt' => 'Keep old key']), 'folio', str_repeat('a', 40)],
];
foreach ($fixtures as $fixture) {
    historyGroupBackfillInsert($fixture[0], $fixture[1], $fixture[2], $fixture[3], $fixture[4], $fixture[5]);
}

historyGroupBackfillAssertSame('Array question', HistoryGroupKeyService::questionFromMetadata([
    'originalPrompt' => ' ', 'originalName' => ' Array question ', 'nlPrompt' => 'later question',
]), 'The helper accepts arrays and uses the first non-blank metadata field.');
historyGroupBackfillAssertSame('Object question', HistoryGroupKeyService::questionFromMetadata(
    (object) ['nlPrompt' => 'Object question']
), 'The helper accepts decoded metadata objects.');
historyGroupBackfillAssertSame('', HistoryGroupKeyService::questionFromMetadata([
    'originalPrompt' => true, 'originalName' => 42, 'nlPrompt' => ['Open invoices'],
]), 'Non-string prompt values are not candidates.');
historyGroupBackfillAssertSame([], HistoryGroupKeyService::metadataArray('[1]'), 'A JSON array root is not metadata.');
historyGroupBackfillAssertSame([], HistoryGroupKeyService::metadataArray('["x"]'), 'A JSON string-array root is not metadata.');
historyGroupBackfillAssertSame(
    HistoryGroupKeyService::buildForQuestion('Open invoices', 'folio', null),
    HistoryGroupKeyService::buildForStoredRow(json_encode([
        'originalPrompt' => 'Open invoices', 'resolvedContext' => ['campus' => 42],
    ]), 'folio'),
    'Non-string campus values are ignored.'
);

$job = new QueryJob();
$job->metadata = json_encode(json_encode([
    'originalPrompt' => 'Stored double-encoded question',
    'askAiProvenance' => ['generationId' => 'synthetic-generation'],
]));
$job->name = 'History title fallback';
$promptMethod = new ReflectionMethod(FolioQueryController::class, 'getQueryJobOriginalPrompt');
$metadataMethod = new ReflectionMethod(FolioQueryController::class, 'decodeQueryJobMetadata');
if (PHP_VERSION_ID < 80100) {
    $promptMethod->setAccessible(true);
    $metadataMethod->setAccessible(true);
}
$historyController = new FolioQueryController('folio-query', Yii::$app);
historyGroupBackfillAssertSame(
    'Stored double-encoded question',
    $promptMethod->invoke($historyController, $job),
    'History prompt extraction uses the shared helper and decodes twice.'
);
historyGroupBackfillAssertSame(
    ['generationId' => 'synthetic-generation'],
    $metadataMethod->invoke($historyController, $job)['askAiProvenance'] ?? null,
    'History provenance reads the same double-decoded metadata.'
);
$job->metadata = '{invalid';
historyGroupBackfillAssertSame(
    'History title fallback',
    $promptMethod->invoke($historyController, $job),
    'History retains its title fallback when metadata has no prompt.'
);

$db = Yii::$app->db;
$db->statements = [];
$controller->output = '';
historyGroupBackfillAssertSame(yii\console\ExitCode::OK, $controller->actionBackfillQuestions(), 'The question backfill succeeds.');
historyGroupBackfillAssertSame("Backfilled 5 Ask AI history rows (3 skipped).\n", $controller->output, 'The command reports exact update and skip counts.');

$expectedKeys = [
    'prompt' => HistoryGroupKeyService::buildForQuestion('Please show me the reference books?', 'folio', 'Smith College'),
    'original-name' => HistoryGroupKeyService::buildForQuestion('Show counts by year', null, null),
    'nl-prompt' => HistoryGroupKeyService::buildForQuestion('Find local acquisitions', 'local', null),
    'blank-prompt' => HistoryGroupKeyService::buildForQuestion('Open invoices', 'folio', null),
    'double-encoded' => HistoryGroupKeyService::buildForQuestion('Count recent requests', 'folio', null),
];
foreach ($expectedKeys as $id => $expectedKey) {
    $actualKey = $db->createCommand('SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => $id])->queryScalar();
    historyGroupBackfillAssertSame($expectedKey, $actualKey, 'Backfill key for ' . $id . ' matches buildForQuestion.');
}
historyGroupBackfillAssertSame(null, $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'invalid-json']
)->queryScalar(), 'Invalid metadata and a meaningful name are skipped.');
historyGroupBackfillAssertSame(null, $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'no-metadata']
)->queryScalar(), 'Missing metadata is skipped.');
historyGroupBackfillAssertSame(null, $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'filler-only']
)->queryScalar(), 'A question that normalizes to empty is skipped.');
historyGroupBackfillAssertSame(null, $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'not-ask']
)->queryScalar(), 'Non-Ask rows remain unchanged.');
historyGroupBackfillAssertSame(str_repeat('a', 40), $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'already-keyed']
)->queryScalar(), 'Already-keyed rows remain unchanged.');

$controller->output = '';
historyGroupBackfillAssertSame(yii\console\ExitCode::OK, $controller->actionBackfillQuestions(), 'Rerunning the backfill succeeds.');
historyGroupBackfillAssertSame("Backfilled 0 Ask AI history rows (3 skipped).\n", $controller->output, 'The backfill is idempotent.');

$db->createCommand('DROP TABLE query_jobs')->execute();
historyGroupBackfillTable(true);
for ($index = 1; $index <= 500; $index++) {
    historyGroupBackfillInsert('skip-' . str_pad((string) $index, 4, '0', STR_PAD_LEFT), 'nl', 'Synthetic title', '{}', 'folio');
}
historyGroupBackfillInsert('zzz-eligible', 'nl', 'Different name', '{"originalPrompt":"Batch boundary question"}', 'local');
$db->statements = [];
$controller->output = '';
historyGroupBackfillAssertSame(yii\console\ExitCode::OK, $controller->actionBackfillQuestions(), 'The 501-row backfill succeeds.');
historyGroupBackfillAssertSame("Backfilled 1 Ask AI history rows (500 skipped).\n", $controller->output, 'The cursor advances beyond a wholly skipped 500-row batch.');
$batchReads = [];
foreach ($db->statements as $statement) {
    if (preg_match('/^SELECT .* FROM `query_jobs`/i', $statement[0])) {
        $batchReads[] = $statement;
    }
}
historyGroupBackfillAssertSame(true, count($batchReads) >= 2, 'The 501-row run performs a second batch read.');
$projection = 'SELECT `id`, `name`, `metadata`, `data_source` FROM `query_jobs`';
foreach ($batchReads as $batchRead) {
    historyGroupBackfillAssertSame($projection, substr($batchRead[0], 0, strlen($projection)), 'A batch reads exactly the four selected columns.');
    historyGroupBackfillAssertSame(true, strpos($batchRead[0], 'LIMIT 500') !== false, 'Each batch read is limited to 500 rows.');
    historyGroupBackfillAssertSame(false, preg_match('/SELECT\s+\*/i', $batchRead[0]) === 1, 'A batch does not read SELECT *.');
}
historyGroupBackfillAssertSame('skip-0500', $batchReads[1][1][':qp1'] ?? null, 'The second batch is bound to the last ID read by the first batch.');
historyGroupBackfillAssertSame(true, strpos($batchReads[1][0], '`id` > :qp1') !== false, 'The second batch uses the ID keyset cursor.');
historyGroupBackfillAssertSame(
    HistoryGroupKeyService::buildForQuestion('Batch boundary question', 'local', null),
    $db->createCommand('SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'zzz-eligible'])->queryScalar(),
    'The eligible row after 500 skipped rows receives its group key.'
);

$db->createCommand('DROP TABLE query_jobs')->execute();
historyGroupBackfillTable(true);
historyGroupBackfillInsert('first-update', 'nl', 'First title', '{"originalPrompt":"First eligible question"}', 'folio');
historyGroupBackfillInsert('second-update', 'nl', 'Second title', '{"originalPrompt":"Second eligible question"}', 'folio');
$db->failUpdateId = 'second-update';
$controller->errorOutput = '';
historyGroupBackfillAssertSame(
    yii\console\ExitCode::UNSPECIFIED_ERROR,
    $controller->actionBackfillQuestions(),
    'A database error returns a non-zero console exit code.'
);
historyGroupBackfillAssertSame(true, strpos($controller->errorOutput, 'synthetic update failure') !== false, 'A database error is reported on stderr.');
historyGroupBackfillAssertSame(null, $db->createCommand(
    'SELECT history_group_key FROM query_jobs WHERE id = :id', [':id' => 'first-update']
)->queryScalar(), 'The first update in a failed batch rolls back.');

fwrite(STDOUT, "History group backfill test passed\n");
