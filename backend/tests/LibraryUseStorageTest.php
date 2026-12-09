<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/ApiKeyRedactor.php';
require_once __DIR__ . '/../services/ApiKeyRedactionScanner.php';
require_once __DIR__ . '/../services/ApiKeyRedactionSyntax.php';
require_once __DIR__ . '/../services/ApiKeyRedactionSerialized.php';
require_once __DIR__ . '/../services/LibraryUseCountWriter.php';
require_once __DIR__ . '/../services/LibraryUseImportLog.php';

use app\services\LibraryUseCountWriter;
use app\services\LibraryUseImportLog;
use yii\web\Application;

$app = new Application([
    'id' => 'library-use-storage-test',
    'basePath' => dirname(__DIR__),
    'components' => ['db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:']],
]);
$app->errorHandler->unregister();
$db = $app->db;
$db->createCommand('PRAGMA foreign_keys = ON')->execute();
$db->createCommand('CREATE TABLE users (id INTEGER PRIMARY KEY)')->execute();
$db->createCommand('CREATE TABLE library_use_imports (
    id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL, place_key TEXT NOT NULL,
    kind TEXT NOT NULL, range_start TEXT NOT NULL, range_end TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'running\',
    rows_written INTEGER NOT NULL DEFAULT 0, error_message TEXT NULL, started_by_user_id INTEGER NULL,
    started_at TEXT NOT NULL, finished_at TEXT NULL,
    FOREIGN KEY (started_by_user_id) REFERENCES users(id) ON DELETE SET NULL
)')->execute();
$db->createCommand('CREATE TABLE library_use_counts (
    source TEXT NOT NULL, metric TEXT NOT NULL, place_key TEXT NOT NULL, grain TEXT NOT NULL,
    period_start TEXT NOT NULL, value DECIMAL(14,4) NOT NULL, import_id INTEGER NOT NULL,
    PRIMARY KEY (source, metric, place_key, grain, period_start),
    FOREIGN KEY (import_id) REFERENCES library_use_imports(id) ON DELETE RESTRICT
)')->execute();

$failures = [];
function libraryUseCheck($condition, string $message): void
{
    global $failures;
    if (!$condition) $failures[] = $message;
}

function libraryUseImport($db): int
{
    $db->createCommand()->insert('library_use_imports', [
        'source' => 'fixture', 'place_key' => 'place', 'kind' => 'file',
        'range_start' => '2026-01-01', 'range_end' => '2026-01-31', 'started_at' => '2026-01-01 00:00:00',
    ])->execute();
    return (int)$db->getLastInsertID();
}

function libraryUseRows($db, string $where, array $params = []): array
{
    return $db->createCommand('SELECT source, metric, place_key, grain, period_start, value, import_id'
        . ' FROM library_use_counts WHERE ' . $where . ' ORDER BY period_start', $params)->queryAll();
}

function libraryUseNeighborCount($db): int
{
    return (int)$db->createCommand(
        'SELECT COUNT(*) FROM library_use_counts WHERE NOT'
            . " (source = 'occuspace' AND metric = 'entries' AND place_key = '878' AND grain = 'hour'"
            . " AND period_start >= '2026-01-01 00:00:00' AND period_start < '2026-01-03 00:00:00')"
    )->queryScalar();
}

$writer = new LibraryUseCountWriter($db);
$import1 = libraryUseImport($db);
$import2 = libraryUseImport($db);
$target = ['source' => 'occuspace', 'metric' => 'entries', 'place_key' => '878', 'grain' => 'hour'];
$db->createCommand()->insert('library_use_counts', $target + [
    'period_start' => '2025-12-31 23:00:00', 'value' => 4, 'import_id' => $import1,
])->execute();
foreach ([
    ['vea', 'entries', '878', 'hour', '2026-01-01 00:00:00'],
    ['occuspace', 'exits', '878', 'hour', '2026-01-01 00:00:00'],
    ['occuspace', 'entries', 'other', 'hour', '2026-01-01 00:00:00'],
    ['occuspace', 'entries', '878', 'day', '2026-01-01 00:00:00'],
    ['occuspace', 'entries', '878', 'hour', '2026-01-03 00:00:00'],
] as $neighbor) {
    $db->createCommand()->insert('library_use_counts', [
        'source' => $neighbor[0], 'metric' => $neighbor[1], 'place_key' => $neighbor[2], 'grain' => $neighbor[3],
        'period_start' => $neighbor[4], 'value' => 8, 'import_id' => $import1,
    ])->execute();
}
$rows = [
    ['period_start' => '2026-01-01 00:00:00', 'value' => 1],
    ['period_start' => '2026-01-02 23:00:00', 'value' => 2],
];
libraryUseCheck($writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', $rows, $import1) === 2, 'A first write returns its row count.');
libraryUseCheck($writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', $rows, $import2) === 2, 'A rewrite returns its row count.');
$stored = libraryUseRows($db, 'source = :source AND metric = :metric AND place_key = :place AND grain = :grain', [
    ':source' => 'occuspace', ':metric' => 'entries', ':place' => '878', ':grain' => 'hour',
]);
libraryUseCheck(count($stored) === 4, 'A rewrite replaces target rows while retaining adjacent dates and the other source, metric, place, and grain.');
libraryUseCheck(count(array_filter($stored, function ($row) use ($import2) { return (int)$row['import_id'] === $import2; })) === 2, 'A repeated write uses the latest import id without duplicates.');
libraryUseCheck(libraryUseNeighborCount($db) === 6, 'A rewrite leaves all neighboring source, metric, place, grain, and date rows untouched.');
$writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', [
    ['period_start' => '2026-01-01 00:00:00', 'value' => 9],
], $import2);
libraryUseCheck(count(libraryUseRows($db, "source = 'occuspace' AND metric = 'entries' AND place_key = '878' AND grain = 'hour' AND period_start >= '2026-01-01' AND period_start < '2026-01-03'")) === 1, 'A shorter rewrite removes target rows absent from the new complete answer.');
libraryUseCheck(libraryUseNeighborCount($db) === 6, 'A shorter rewrite still leaves neighboring rows untouched.');

$originalImport = libraryUseImport($db);
$writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-02-01', '2026-02-01', [
    ['period_start' => '2026-02-01 01:00:00', 'value' => 5],
], $originalImport);
$db->getMasterPdo()->exec("CREATE TRIGGER fail_library_use_insert BEFORE INSERT ON library_use_counts BEGIN SELECT RAISE(ABORT, 'synthetic insert failure'); END");
$failedWrite = false;
try {
    $writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-02-01', '2026-02-01', [
        ['period_start' => '2026-02-01 02:00:00', 'value' => 6],
    ], $import2);
} catch (Throwable $error) {
    $failedWrite = true;
}
$db->createCommand('DROP TRIGGER fail_library_use_insert')->execute();
$rollbackRows = libraryUseRows($db, "source = 'occuspace' AND metric = 'entries' AND place_key = '878' AND period_start LIKE '2026-02-01 %'");
libraryUseCheck($failedWrite && count($rollbackRows) === 1 && $rollbackRows[0]['period_start'] === '2026-02-01 01:00:00'
    && (int)$rollbackRows[0]['import_id'] === $originalImport, 'A failed insert rolls back the delete and preserves original values and import ids.');

$refusalImport = libraryUseImport($db);
$writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [
    ['period_start' => '2026-03-01 01:00:00', 'value' => 12],
], $refusalImport);
$invalidCases = [
    ['hour', [['period_start' => '2026-03-02 01:00:00', 'value' => 1]]],
    ['day', [['period_start' => '2026-03-01 01:00:00', 'value' => 1]]],
    ['hour', [['period_start' => '2026-03-01 01:30:00', 'value' => 1]]],
    ['hour', [['period_start' => '2026-03-01 01:00:00', 'value' => 1], ['period_start' => '2026-03-01 01:00:00', 'value' => 2]]],
    ['hour', [['period_start' => '2026-03-01 01:00:00', 'value' => 10000000000]]],
    ['hour', [['period_start' => '2026-03-01 01:00:00', 'value' => INF]]],
    ['hour', [['period_start' => '2026-03-01 01:00:00', 'value' => 'not numeric']]],
];
foreach ($invalidCases as $case) {
    $refused = false;
    try {
        $writer->writePeriod('occuspace', 'refusal', 'entries', $case[0], '2026-03-01', '2026-03-01', $case[1], $import2);
    } catch (InvalidArgumentException $error) {
        $refused = true;
    }
    $original = libraryUseRows($db, "source = 'occuspace' AND metric = 'entries' AND place_key = 'refusal'");
    libraryUseCheck($refused && count($original) === 1 && (int)$original[0]['import_id'] === $refusalImport,
        'An invalid write is refused before changing stored rows.');
}
$writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [], $import2);
libraryUseCheck(count(libraryUseRows($db, "source = 'occuspace' AND place_key = 'refusal'")) === 0, 'An empty complete answer clears only its requested range.');
$writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [
    ['period_start' => '2026-03-01 01:00:00', 'value' => 0],
], $import2);
libraryUseCheck((float)libraryUseRows($db, "source = 'occuspace' AND place_key = 'refusal'")[0]['value'] === 0.0, 'A measured zero is stored as a row.');
$writer->writePeriod('vea', 'rounding', 'entries', 'day', '2026-04-01', '2026-04-01', [
    ['period_start' => '2026-04-01 00:00:00', 'value' => 0.12345],
], $import2);
libraryUseCheck((float)libraryUseRows($db, "source = 'vea' AND place_key = 'rounding'")[0]['value'] === 0.1235, 'Values are rounded half-up to four decimal places.');

$fullDay = [];
for ($hour = 0; $hour < 24; $hour++) {
    $fullDay[] = ['period_start' => sprintf('2026-05-01 %02d:00:00', $hour), 'value' => $hour];
}
$db->createCommand()->insert('library_use_counts', [
    'source' => 'occuspace', 'metric' => 'entries', 'place_key' => 'hours', 'grain' => 'hour',
    'period_start' => '2026-05-02 00:00:00', 'value' => 24, 'import_id' => $import1,
])->execute();
$writer->writePeriod('occuspace', 'hours', 'entries', 'hour', '2026-05-01', '2026-05-01', $fullDay, $import1);
$hours = libraryUseRows($db, "source = 'occuspace' AND place_key = 'hours'");
libraryUseCheck(count($hours) === 25 && $hours[0]['period_start'] === '2026-05-01 00:00:00'
    && $hours[23]['period_start'] === '2026-05-01 23:00:00' && $hours[24]['period_start'] === '2026-05-02 00:00:00',
    'A one-day hourly range accepts 00:00 through 23:00 and leaves the next date untouched.');
$writer->writePeriod('occuspace', 'fall-back', 'entries', 'hour', '2025-11-02', '2025-11-02', [
    ['period_start' => '2025-11-02 01:00:00', 'value' => 7],
], $import1);
$writer->writePeriod('occuspace', 'spring-forward', 'entries', 'hour', '2026-03-08', '2026-03-08', [
    ['period_start' => '2026-03-08 01:00:00', 'value' => 2],
    ['period_start' => '2026-03-08 03:00:00', 'value' => 3],
], $import1);
libraryUseCheck(count(libraryUseRows($db, "source = 'occuspace' AND place_key = 'fall-back'")) === 1
    && count(libraryUseRows($db, "source = 'occuspace' AND place_key = 'spring-forward'")) === 2,
    'Local wall-clock rows accept the merged November hour and a missing March hour.');

$log = new LibraryUseImportLog($db);
$logId = $log->start('vea', 'institution', 'sync', '2026-01-01', '2026-01-01');
$running = $db->createCommand('SELECT status, started_by_user_id FROM library_use_imports WHERE id = :id', [':id' => $logId])->queryOne();
$log->finishOk($logId, 0);
$ok = $db->createCommand('SELECT status, rows_written, finished_at FROM library_use_imports WHERE id = :id', [':id' => $logId])->queryOne();
libraryUseCheck($running['status'] === 'running' && $running['started_by_user_id'] === null
    && $ok['status'] === 'ok' && (int)$ok['rows_written'] === 0 && $ok['finished_at'] !== null,
    'Worker imports start without a user and may finish successfully with zero rows.');
$failedId = $log->start('vea', 'institution', 'backfill', '2026-01-01', '2026-01-02');
$log->finishFailed($failedId, str_repeat('synthetic failure ', 100) . 'Bearer abc123SECRET Authorization: Bearer authSECRET');
$failed = $db->createCommand('SELECT status, error_message, finished_at FROM library_use_imports WHERE id = :id', [':id' => $failedId])->queryOne();
libraryUseCheck($failed['status'] === 'failed' && $failed['finished_at'] !== null && strlen($failed['error_message']) <= 1000
    && strpos($failed['error_message'], 'abc123SECRET') === false && strpos($failed['error_message'], 'authSECRET') === false,
    'Failure messages are redacted before truncation and receive a finish time.');

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " library use storage checks failed:\n");
    foreach ($failures as $failure) fwrite(STDERR, ' - ' . $failure . "\n");
    exit(1);
}
echo "PASS: library use count replacement, validation, wall-clock dates, and import logs\n";
