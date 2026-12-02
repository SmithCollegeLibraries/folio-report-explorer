<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/HistoryGroupingService.php';

use app\services\HistoryGroupingService;
use yii\web\Application;

class HistoryGroupingCountingConnection
{
    public $schema;
    public $commandCount = 0;
    private $connection;

    public function __construct($connection)
    {
        $this->connection = $connection;
        $this->schema = $connection->schema;
    }

    public function createCommand($sql = null, $params = [])
    {
        $this->commandCount++;
        return $this->connection->createCommand($sql, $params);
    }
}

new Application([
    'id' => 'history-grouping-service-test',
    'basePath' => dirname(__DIR__),
    'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
    ],
]);

$db = Yii::$app->db;
$sqliteVersion = $db->createCommand('SELECT sqlite_version()')->queryScalar();
if (version_compare($sqliteVersion, '3.25.0', '<')) {
    fwrite(STDOUT, 'SKIP: SQLite ' . $sqliteVersion . ' lacks window functions; orchestrator runs grouping SQL on MySQL/MariaDB.' . "\n");
    exit(0);
}

$db->createCommand(<<<'SQL'
CREATE TABLE query_jobs (
    id TEXT PRIMARY KEY,
    sql_text TEXT NOT NULL,
    params TEXT NULL,
    source TEXT DEFAULT 'report',
    data_source TEXT DEFAULT 'folio',
    name TEXT NULL,
    user_id INTEGER NULL,
    status TEXT DEFAULT 'completed',
    result_columns TEXT NULL,
    result_rows TEXT NULL,
    row_count INTEGER DEFAULT 0,
    execution_time_ms INTEGER DEFAULT 0,
    error_message TEXT NULL,
    progress_message TEXT NULL,
    output_mode TEXT DEFAULT 'table',
    export_file_path TEXT NULL,
    created_at TEXT NOT NULL,
    started_at TEXT NULL,
    completed_at TEXT NULL,
    history_group_key CHAR(40) NULL,
    metadata TEXT NULL
)
SQL
)->execute();

$db->createCommand(<<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    email TEXT NULL
)
SQL
)->execute();
$db->createCommand()->batchInsert('users', ['id', 'email'], [[7, 'owner@example.test'], [8, 'other@example.test']])->execute();

$service = new HistoryGroupingService($db);
$failures = [];

function historyGroupingAssertSame($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true));
    }
}

function historyGroupingCase($name, $callback)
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

function historyGroupingReset($db)
{
    $db->createCommand('DELETE FROM query_jobs')->execute();
}

function historyGroupingJob($db, $id, $owner, $key, $status, $created, $completed = null, $name = 'Synthetic report', $sqlText = 'SELECT 1', $source = 'report')
{
    $db->createCommand()->insert('query_jobs', [
        'id' => $id,
        'sql_text' => $sqlText,
        'params' => '{}',
        'source' => $source,
        'data_source' => 'folio',
        'name' => $name,
        'user_id' => $owner,
        'status' => $status,
        'progress_message' => ucfirst($status),
        'row_count' => 3,
        'created_at' => $created,
        'started_at' => $status === 'completed' ? null : $created,
        'completed_at' => $completed,
        'history_group_key' => $key,
    ])->execute();
}

historyGroupingCase('list groups only equal owner and key, keeping different settings, owners, NULL owners, and NULL keys separate', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'owner-a-new', 7, 'key-a', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'owner-a-old', 7, 'key-a', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'different-settings', 7, 'key-b', 'completed', '2026-07-19 10:04:00', '2026-07-19 10:05:00');
    historyGroupingJob($db, 'different-owner', 8, 'key-a', 'completed', '2026-07-19 10:06:00', '2026-07-19 10:07:00');
    historyGroupingJob($db, 'deleted-owner-a', null, 'key-a', 'completed', '2026-07-19 10:08:00', '2026-07-19 10:09:00');
    historyGroupingJob($db, 'deleted-owner-b', null, 'key-a', 'completed', '2026-07-19 10:10:00', '2026-07-19 10:11:00');
    historyGroupingJob($db, 'null-key-a', 7, null, 'completed', '2026-07-19 10:12:00', '2026-07-19 10:13:00');
    historyGroupingJob($db, 'null-key-b', 7, null, 'completed', '2026-07-19 10:14:00', '2026-07-19 10:15:00');

    $result = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame(7, $result['total'], 'Only the same non-NULL owner and key should collapse.');
    $byId = [];
    foreach ($result['items'] as $item) {
        $byId[$item['jobId']] = $item;
    }
    historyGroupingAssertSame(2, $byId['owner-a-new']['runCount'], 'Matching report runs should share a group.');
    historyGroupingAssertSame(1, $byId['deleted-owner-a']['runCount'], 'A NULL owner job must stay a singleton.');
    historyGroupingAssertSame(1, $byId['deleted-owner-b']['runCount'], 'Separate NULL owner jobs must not collapse.');
    historyGroupingAssertSame(1, $byId['null-key-a']['runCount'], 'A NULL group key must stay a singleton.');
    historyGroupingAssertSame(1, $byId['null-key-b']['runCount'], 'Separate NULL-key jobs must not collapse.');
});

historyGroupingCase('Ask jobs group by owner and key, expand, and filter matching members before counting', function () use ($db, $service) {
    historyGroupingReset($db);
    $key = str_repeat('a', 40);
    historyGroupingJob($db, 'nl-new', 7, $key, 'completed', '2026-07-19 10:02:00', null, 'reference books', 'SELECT 1', 'nl');
    historyGroupingJob($db, 'nl-old', 7, $key, 'completed', '2026-07-19 10:00:00', null, 'other Ask question', 'SELECT 1', 'nl');
    historyGroupingJob($db, 'nl-other-owner', 8, $key, 'completed', '2026-07-19 10:01:00', null, 'different owner question', 'SELECT 1', 'nl');
    $options = ['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0, 'source' => 'nl'];

    $list = $service->list($options);
    $byId = [];
    foreach ($list['items'] as $item) {
        $byId[$item['jobId']] = $item;
    }
    historyGroupingAssertSame(2, $list['total'], 'Two owners produce a group and a separate row.');
    historyGroupingAssertSame(2, $byId['nl-new']['runCount'], 'The same user and key group both Ask jobs.');
    historyGroupingAssertSame(1, $byId['nl-other-owner']['runCount'], 'An identical key for another user remains separate.');

    $expanded = $service->expand('nl-new', $options);
    historyGroupingAssertSame(2, $expanded['total'], 'The Ask group expands to both same-owner members.');
    historyGroupingAssertSame(['nl-new', 'nl-old'], array_column($expanded['items'], 'jobId'), 'Expansion returns the Ask jobs.');

    $filtered = $service->list(array_merge($options, ['q' => 'reference']));
    historyGroupingAssertSame(1, $filtered['total'], 'Search leaves the one matching Ask run visible.');
    historyGroupingAssertSame(1, $filtered['items'][0]['runCount'], 'Filtered Ask members determine runCount.');
});

historyGroupingCase('representative is newest by created_at and then greatest id', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'job-a', 7, 'same-key', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'job-z', 7, 'same-key', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'job-y', 7, 'same-key', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');

    $result = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame('job-z', $result['items'][0]['jobId'], 'The larger id wins when created_at ties.');
});

historyGroupingCase('deleting the newest run promotes the next newest group member', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'newest-member', 7, 'delete-key', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'next-member', 7, 'delete-key', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');

    $before = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame('newest-member', $before['items'][0]['jobId'], 'The first representative is the newest member.');
    $db->createCommand()->delete('query_jobs', ['id' => 'newest-member'])->execute();
    $after = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame('next-member', $after['items'][0]['jobId'], 'The next newest member becomes representative.');
    historyGroupingAssertSame(1, $after['items'][0]['runCount'], 'The surviving group count decreases after deletion.');
});

historyGroupingCase('status filter is applied before grouping and run counts use only filtered members', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'completed-run', 7, 'status-key', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'failed-run', 7, 'status-key', 'failed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'running-run', 7, 'status-key', 'running', '2026-07-19 10:04:00');

    $completed = $service->list(['status' => 'completed', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame(1, $completed['total'], 'The completed filter has one visible group.');
    historyGroupingAssertSame('completed-run', $completed['items'][0]['jobId'], 'Only the matching member is a candidate.');
    historyGroupingAssertSame(1, $completed['items'][0]['runCount'], 'Filtered runs determine the group count.');

    $active = $service->list(['status' => 'active', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame(1, $active['items'][0]['runCount'], 'The active filter excludes completed and failed members.');
    historyGroupingAssertSame(1, $active['items'][0]['activeRunCount'], 'The filtered active member contributes to activeRunCount.');
});

historyGroupingCase('Mine only filters groups to the current user', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'mine', 7, 'mine-key', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'theirs', 8, 'theirs-key', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'deleted-owner', null, 'null-owner-key', 'completed', '2026-07-19 10:04:00', '2026-07-19 10:05:00');

    $result = $service->list(['status' => 'all', 'mineOnly' => true, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame(['mine'], array_column($result['items'], 'jobId'), 'Mine only must not include other or deleted owners.');
});

historyGroupingCase('total and paging count grouped rows rather than retained jobs', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'same-a', 7, 'group-a', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'same-b', 7, 'group-a', 'completed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'group-b', 7, 'group-b', 'completed', '2026-07-19 10:04:00', '2026-07-19 10:05:00');
    historyGroupingJob($db, 'group-c', 7, 'group-c', 'completed', '2026-07-19 10:06:00', '2026-07-19 10:07:00');

    $result = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 1, 'offset' => 1]);
    historyGroupingAssertSame(3, $result['total'], 'The total is the number of groups after collapse.');
    historyGroupingAssertSame(1, count($result['items']), 'The page contains the requested number of groups.');
    historyGroupingAssertSame(1, $result['offset'], 'The returned offset identifies the group page.');
});

historyGroupingCase('active groups sort before completed rows and ties use latest activity then id', function () use ($db, $service) {
    historyGroupingReset($db);
    for ($index = 1; $index <= 50; $index++) {
        $id = 'completed-' . str_pad((string)$index, 2, '0', STR_PAD_LEFT);
        historyGroupingJob($db, $id, 7, 'key-' . $id, 'completed', '2026-07-20 10:00:00', '2026-07-20 10:00:00');
    }
    historyGroupingJob($db, 'active-a', 7, 'active-a-key', 'running', '2026-07-19 10:00:00');
    historyGroupingJob($db, 'active-z', 7, 'active-z-key', 'pending_export', '2026-07-19 10:00:00');
    historyGroupingJob($db, 'active-y', 7, 'active-y-key', 'pending', '2026-07-19 09:59:00');

    $result = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame('active-z', $result['items'][0]['jobId'], 'Active groups remain ahead of 50 completed rows and use id as the final tie-break.');
    historyGroupingAssertSame('active-a', $result['items'][1]['jobId'], 'Latest activity sorts active groups before id tie-break.');
    historyGroupingAssertSame('active-y', $result['items'][2]['jobId'], 'Older active activity sorts after newer activity.');
    if (in_array('completed-01', array_column($result['items'], 'jobId'), true)) {
        throw new RuntimeException('The 50 completed rows must not push an active group off page one.');
    }
});

historyGroupingCase('activeRunCount includes pending, pending_export, running, and cancelling members', function () use ($db, $service) {
    historyGroupingReset($db);
    foreach (['pending', 'pending_export', 'running', 'cancelling'] as $index => $status) {
        historyGroupingJob($db, 'active-' . $index, 7, 'all-active', $status, '2026-07-19 10:0' . $index . ':00');
    }

    $result = $service->list(['status' => 'all', 'mineOnly' => false, 'userId' => 7, 'limit' => 50, 'offset' => 0]);
    historyGroupingAssertSame(4, $result['items'][0]['activeRunCount'], 'All four active statuses contribute to the group badge.');
});

historyGroupingCase('expand resolves any member id and applies status filtering, paging, and singleton rules', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'member-one', 7, 'expand-key', 'completed', '2026-07-19 10:00:00', '2026-07-19 10:01:00');
    historyGroupingJob($db, 'member-two', 7, 'expand-key', 'failed', '2026-07-19 10:02:00', '2026-07-19 10:03:00');
    historyGroupingJob($db, 'member-three', 7, 'expand-key', 'completed', '2026-07-19 10:04:00', '2026-07-19 10:05:00');
    historyGroupingJob($db, 'single-null-owner', null, 'expand-key', 'completed', '2026-07-19 10:06:00', '2026-07-19 10:07:00');

    $page = $service->expand('member-two', ['status' => 'all', 'limit' => 1, 'offset' => 1]);
    historyGroupingAssertSame(3, $page['total'], 'A nonrepresentative member resolves the complete owner-key group.');
    historyGroupingAssertSame(1, count($page['items']), 'Expansion uses the requested page size.');
    historyGroupingAssertSame('member-two', $page['items'][0]['jobId'], 'Expansion order is newest first.');

    $filtered = $service->expand('member-two', ['status' => 'completed', 'limit' => 20, 'offset' => 0]);
    historyGroupingAssertSame(2, $filtered['total'], 'Expansion applies the same status filter as the list.');
    historyGroupingAssertSame(1, $service->expand('single-null-owner', ['status' => 'all', 'limit' => 20, 'offset' => 0])['total'], 'An ungrouped NULL-owner job expands as itself.');
});

historyGroupingCase('search matches every term across displayed fields before paging and grouping', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'old-search-match', 7, null, 'completed', '2026-07-19 09:00:00', null, 'Reference collection question', 'SELECT 1', 'nl');
    for ($index = 1; $index <= 51; $index++) {
        historyGroupingJob($db, 'new-unmatched-' . $index, 7, null, 'completed', '2026-07-20 10:' . str_pad((string)$index, 2, '0', STR_PAD_LEFT) . ':00');
    }
    $match = $service->list(['q' => 'reference owner@example.test', 'limit' => 1, 'offset' => 0]);
    historyGroupingAssertSame(1, $match['total'], 'A result beyond the unfiltered first page is returned on filtered page one.');
    historyGroupingAssertSame('old-search-match', $match['items'][0]['jobId'], 'Terms may match the name and runner email separately.');
    $reversed = $service->list(['q' => 'OWNER@example.test reference', 'limit' => 1, 'offset' => 0]);
    historyGroupingAssertSame('old-search-match', $reversed['items'][0]['jobId'], 'Term order does not affect matching and ASCII case is ignored.');
    historyGroupingAssertSame(0, $service->list(['q' => 'reference missing'])['total'], 'Every term is required.');
    historyGroupingAssertSame(1, $service->list(['q' => 'reference', 'source' => 'nl'])['total'], 'A valid source filters before grouping.');
    historyGroupingAssertSame(51, $service->list(['source' => 'report'])['total'], 'The report source filters to reports only.');
    historyGroupingAssertSame(52, $service->list(['source' => 'unknown'])['total'], 'Unknown sources leave the list unfiltered.');
    historyGroupingAssertSame(52, $service->list(['q' => ['missing'], 'source' => ['nl']])['total'], 'Non-string q and source values are ignored.');
    historyGroupingAssertSame(52, $service->list(['q' => " \t "])['total'], 'Whitespace-only q leaves the list unfiltered.');
});

historyGroupingCase('search includes SQL text and does not search hidden metadata', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'sql-text-match', 7, null, 'completed', '2026-07-19 10:00:00', null, 'Other visible name', 'SELECT sql-only-token');
    historyGroupingJob($db, 'metadata-only', 7, null, 'completed', '2026-07-19 10:01:00', null, 'Other hidden name');
    $db->createCommand()->update('query_jobs', ['metadata' => '{"prompt":"hidden-prompt-token"}'], ['id' => 'metadata-only'])->execute();
    historyGroupingAssertSame(['sql-text-match'], array_column($service->list(['q' => 'sql-only-token'])['items'], 'jobId'), 'Displayed SQL text is searchable.');
    historyGroupingAssertSame(0, $service->list(['q' => 'hidden-prompt-token'])['total'], 'Hidden metadata is not searched across owners.');
});
historyGroupingCase('search handles zero, Unicode whitespace, the eight-term cap, multibyte truncation, and literal LIKE characters', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'zero-term', 7, null, 'completed', '2026-07-19 10:00:00', null, 'Item 0 value');
    historyGroupingJob($db, 'whitespace-terms', 7, null, 'completed', '2026-07-19 10:01:00', null, 'Alpha beta gamma');
    historyGroupingJob($db, 'eight-terms', 7, null, 'completed', '2026-07-19 10:02:00', null, 'one two three four five six seven eight');
    $longTerm = str_repeat('x', 199) . 'é';
    historyGroupingJob($db, 'multibyte-boundary', 7, null, 'completed', '2026-07-19 10:03:00', null, $longTerm);
    historyGroupingAssertSame(['zero-term'], array_column($service->list(['q' => '0'])['items'], 'jobId'), 'Zero is retained as a search term.');
    historyGroupingAssertSame(['zero-term'], array_column($service->list(['q' => str_repeat(' ', 200) . '0'])['items'], 'jobId'), 'Leading spaces are trimmed before the 200-character limit.');
    historyGroupingAssertSame(['whitespace-terms'], array_column($service->list(['q' => "alpha\tbeta\ngamma"])['items'], 'jobId'), 'Tabs and newlines split terms.');
    historyGroupingAssertSame(1, $service->list(['q' => "alpha\u{00A0}beta"])['total'], 'Unicode whitespace splits terms.');
    historyGroupingAssertSame(['eight-terms'], array_column($service->list(['q' => 'one two three four five six seven eight absent'])['items'], 'jobId'), 'Only the first eight distinct terms are used.');
    historyGroupingAssertSame(0, $service->list(['q' => 'one two three four five six seven one absent'])['total'], 'Duplicate terms do not consume the eight-term limit.');
    historyGroupingAssertSame(['multibyte-boundary'], array_column($service->list(['q' => $longTerm . 'ignored'])['items'], 'jobId'), 'The 200-character limit does not split a multibyte character.');
    foreach (['%', '_', '\\', '!'] as $index => $literal) {
        historyGroupingReset($db);
        historyGroupingJob($db, 'literal-' . $index, 7, null, 'completed', '2026-07-19 10:00:00', null, 'contains ' . $literal . ' marker');
        historyGroupingAssertSame(1, $service->list(['q' => $literal])['total'], 'The LIKE metacharacter ' . $literal . ' is matched literally.');
        $db->createCommand()->update('query_jobs', ['name' => 'unrelated marker'], ['id' => 'literal-' . $index])->execute();
        historyGroupingAssertSame(0, $service->list(['q' => $literal])['total'], 'The LIKE metacharacter ' . $literal . ' is not treated as a wildcard.');
    }
});

historyGroupingCase('search filters grouped run counts, chooses the newest matching representative, and expands from an unmatched anchor', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'group-old-match', 7, 'search-group', 'completed', '2026-07-19 10:00:00', null, 'needle old');
    historyGroupingJob($db, 'group-active-match', 7, 'search-group', 'running', '2026-07-19 10:01:00', null, 'needle active');
    historyGroupingJob($db, 'group-newest-miss', 7, 'search-group', 'running', '2026-07-19 10:02:00', null, 'different text');
    historyGroupingJob($db, 'same-key-other-owner', 8, 'search-group', 'completed', '2026-07-19 10:03:00', null, 'needle other');
    $result = $service->list(['q' => 'needle']);
    historyGroupingAssertSame(2, $result['total'], 'The same key under another owner remains a separate matching row.');
    $group = null;
    foreach ($result['items'] as $item) {
        if ($item['jobId'] === 'group-active-match') $group = $item;
    }
    historyGroupingAssertSame('group-active-match', $group['jobId'], 'The newest matching run represents the group.');
    historyGroupingAssertSame(2, $group['runCount'], 'Only matching runs contribute to runCount.');
    historyGroupingAssertSame(1, $group['activeRunCount'], 'Only matching active runs contribute to activeRunCount.');
    $combined = $service->list(['q' => 'needle', 'source' => 'report', 'status' => 'completed', 'mineOnly' => true, 'userId' => 7]);
    historyGroupingAssertSame(1, $combined['total'], 'Search, source, status, and Mine combine in one view.');
    historyGroupingAssertSame('group-old-match', $combined['items'][0]['jobId'], 'The combined filter selects the matching completed run.');
    $expanded = $service->expand('group-newest-miss', ['q' => 'needle', 'limit' => 1, 'offset' => 0]);
    historyGroupingAssertSame(2, $expanded['total'], 'An unmatched anchor resolves its group and filters members.');
    historyGroupingAssertSame('group-active-match', $expanded['items'][0]['jobId'], 'Expanded members are filtered and ordered.');
    $empty = $service->expand('group-newest-miss', ['q' => 'absent']);
    historyGroupingAssertSame(true, $empty['found'], 'An existing anchor remains found when no members match.');
    historyGroupingAssertSame(0, $empty['total'], 'An existing anchor with no matching member is empty.');
    historyGroupingAssertSame([], $empty['items'], 'An existing anchor with no matching member returns no items.');
    historyGroupingAssertSame(false, $service->expand('missing-anchor', ['q' => 'absent'])['found'], 'A missing anchor remains not found.');
});

historyGroupingCase('search supports NULL owners, missing users tables, Mine without a user, and avoids an empty-page recount', function () use ($db, $service) {
    historyGroupingReset($db);
    historyGroupingJob($db, 'null-owner-match', null, null, 'completed', '2026-07-19 10:00:00', null, 'orphan search term');
    historyGroupingAssertSame(1, $service->list(['q' => 'orphan'])['total'], 'A NULL user id can match by name.');
    historyGroupingAssertSame(0, $service->list(['mineOnly' => true, 'userId' => null])['total'], 'Mine with no current user returns no rows.');
    $db->createCommand('DROP TABLE users')->execute();
    $withoutUsers = new HistoryGroupingService($db);
    historyGroupingAssertSame(1, $withoutUsers->list(['q' => 'orphan'])['total'], 'Search still works when users is absent.');
    $db->createCommand(<<<'SQL'
CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NULL)
SQL
    )->execute();
    $db->createCommand()->batchInsert('users', ['id', 'email'], [[7, 'owner@example.test'], [8, 'other@example.test']])->execute();
    $countingDb = new HistoryGroupingCountingConnection($db);
    $countingService = new HistoryGroupingService($countingDb);
    $empty = $countingService->list(['q' => 'no matching term', 'offset' => 0]);
    historyGroupingAssertSame(0, $empty['total'], 'An empty first page has a zero total.');
    historyGroupingAssertSame(1, $countingDb->commandCount, 'An empty first page does not run a second count query.');
});

historyGroupingCase('search pages all 51 matching group members while list total remains one row', function () use ($db, $service) {
    historyGroupingReset($db);
    for ($index = 1; $index <= 51; $index++) {
        $created = '2026-07-19 10:' . str_pad((string) floor($index / 60), 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) ($index % 60), 2, '0', STR_PAD_LEFT);
        historyGroupingJob($db, 'many-match-' . $index, 7, 'many-match-key', 'completed', $created, null, 'needle run');
    }
    $list = $service->list(['q' => 'needle']);
    historyGroupingAssertSame(1, $list['total'], 'Matching group members still count as one History row.');
    historyGroupingAssertSame(51, $list['items'][0]['runCount'], 'The representative counts all matching runs.');
    $firstPage = $service->expand('many-match-51', ['q' => 'needle', 'limit' => 20, 'offset' => 0]);
    $lastPage = $service->expand('many-match-51', ['q' => 'needle', 'limit' => 20, 'offset' => 40]);
    historyGroupingAssertSame(51, $firstPage['total'], 'Expansion total counts matching members.');
    historyGroupingAssertSame(20, count($firstPage['items']), 'Expansion pages the first twenty matching members.');
    historyGroupingAssertSame(11, count($lastPage['items']), 'Expansion pages the final matching members.');
});

historyGroupingCase('search works with the pre-063 query_jobs schema', function () {
    $legacyDb = new \yii\db\Connection(['dsn' => 'sqlite::memory:']);
    $legacyDb->open();
    $legacyDb->createCommand(<<<'SQL'
CREATE TABLE query_jobs (
    id TEXT PRIMARY KEY, sql_text TEXT, source TEXT, data_source TEXT, name TEXT, user_id INTEGER,
    status TEXT, row_count INTEGER, execution_time_ms INTEGER, created_at TEXT, started_at TEXT,
    completed_at TEXT, progress_message TEXT, error_message TEXT
)
SQL
    )->execute();
    $legacyDb->createCommand()->batchInsert('query_jobs', ['id', 'name', 'status', 'created_at'], [
        ['legacy-match', 'legacy needle', 'completed', '2026-07-19 10:00:00'],
        ['legacy-no-match', 'legacy other', 'completed', '2026-07-19 10:01:00'],
    ])->execute();
    $legacy = (new HistoryGroupingService($legacyDb))->list(['q' => 'needle']);
    historyGroupingAssertSame(1, $legacy['total'], 'The optional group column does not prevent search.');
    historyGroupingAssertSame(['legacy-match'], array_column($legacy['items'], 'jobId'), 'Only matching legacy rows are returned as singletons.');
    $legacyDb->close();
});

fwrite(STDOUT, count($failures) . " history grouping service case(s) failed; SQLite " . $sqliteVersion . " supports window functions.\n");
exit($failures === [] ? 0 : 1);
