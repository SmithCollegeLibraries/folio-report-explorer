<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/LibraryUseCountWriter.php';

use app\services\LibraryUseCountWriter;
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
        . ' FROM library_use_counts WHERE ' . $where
        . ' ORDER BY source, metric, place_key, grain, period_start', $params)->queryAll();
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
$neighborWhere = "NOT (source = 'occuspace' AND metric = 'entries' AND place_key = '878' AND grain = 'hour'"
    . " AND period_start >= '2026-01-01 00:00:00' AND period_start < '2026-01-03 00:00:00')";
$neighborRowsBefore = libraryUseRows($db, $neighborWhere);
libraryUseCheck(count($neighborRowsBefore) === 6, 'The neighboring fixture has all six rows before the first write.');
libraryUseCheck($writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', $rows, $import1) === 2, 'A first write returns its row count.');
libraryUseCheck($writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', $rows, $import2) === 2, 'A rewrite returns its row count.');
$stored = libraryUseRows($db, 'source = :source AND metric = :metric AND place_key = :place AND grain = :grain', [
    ':source' => 'occuspace', ':metric' => 'entries', ':place' => '878', ':grain' => 'hour',
]);
libraryUseCheck(count($stored) === 4, 'A rewrite replaces target rows while retaining adjacent dates and the other source, metric, place, and grain.');
libraryUseCheck(count(array_filter($stored, function ($row) use ($import2) { return (int)$row['import_id'] === $import2; })) === 2, 'A repeated write uses the latest import id without duplicates.');
libraryUseCheck(libraryUseRows($db, $neighborWhere) === $neighborRowsBefore, 'A rewrite leaves every neighboring row and column unchanged.');
$writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-01-01', '2026-01-02', [
    ['period_start' => '2026-01-01 00:00:00', 'value' => 9],
], $import2);
$shorterRows = libraryUseRows($db, "source = 'occuspace' AND metric = 'entries' AND place_key = '878' AND grain = 'hour' AND period_start >= '2026-01-01' AND period_start < '2026-01-03'");
libraryUseCheck(count($shorterRows) === 1 && $shorterRows[0]['period_start'] === '2026-01-01 00:00:00'
    && (float)$shorterRows[0]['value'] === 9.0 && (int)$shorterRows[0]['import_id'] === $import2,
    'A shorter rewrite keeps exactly the requested period, value 9, and latest import id.');
libraryUseCheck(libraryUseRows($db, $neighborWhere) === $neighborRowsBefore, 'A shorter rewrite leaves every neighboring row and column unchanged.');

$originalImport = libraryUseImport($db);
$writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-02-01', '2026-02-01', [
    ['period_start' => '2026-02-01 01:00:00', 'value' => 5],
], $originalImport);
$db->getMasterPdo()->exec("CREATE TRIGGER fail_library_use_insert BEFORE INSERT ON library_use_counts BEGIN SELECT RAISE(ABORT, 'synthetic insert failure'); END");
$beforeRollback = libraryUseRows($db, '1=1');
$failedWrite = false;
$failureMessage = '';
try {
    $writer->writePeriod('occuspace', '878', 'entries', 'hour', '2026-02-01', '2026-02-01', [
        ['period_start' => '2026-02-01 02:00:00', 'value' => 6],
    ], $import2);
} catch (Throwable $error) {
    $failedWrite = true;
    $failureMessage = $error->getMessage();
}
$db->createCommand('DROP TRIGGER fail_library_use_insert')->execute();
libraryUseCheck($failedWrite && strpos($failureMessage, 'synthetic insert failure') !== false
    && libraryUseRows($db, '1=1') === $beforeRollback, 'A forced insert error rolls back the delete and preserves every row, including value 5 and its import id.');

$refusalImport = libraryUseImport($db);
$writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [
    ['period_start' => '2026-03-01 01:00:00', 'value' => 12],
], $refusalImport);
$db->createCommand()->insert('library_use_counts', [
    'source' => 'occuspace', 'metric' => 'entries', 'place_key' => 'refusal', 'grain' => 'hour',
    'period_start' => '2026-03-02 00:00:00', 'value' => 13, 'import_id' => $refusalImport,
])->execute();
$invalidCases = [
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-02 00:00:00', 'value' => 1]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-02-28 23:00:00', 'value' => 1]]],
    ['day', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => 1]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:30:00', 'value' => 1]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => 1], ['period_start' => '2026-03-01 01:00:00', 'value' => 2]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => 10000000000]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => -10000000000]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => INF]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => NAN]]],
    ['hour', '2026-03-01', '2026-03-01', [['period_start' => '2026-03-01 01:00:00', 'value' => 'not numeric']]],
    ['hour', '2026-03-02', '2026-03-01', []],
    ['week', '2026-03-01', '2026-03-01', []],
    ['hour', '2026-03-01', "2026-03-02\n", [], 'Dates must use Y-m-d'],
    ['hour', '2026-03-01', '2026-03-01', [
        ['period_start' => "2026-03-01 01:00:00\n", 'value' => 1],
    ], 'period_start must use Y-m-d H:i:s'],
];
foreach ($invalidCases as $case) {
    $errorMessage = null;
    $beforeInvalid = libraryUseRows($db, '1=1');
    try {
        $writer->writePeriod('occuspace', 'refusal', 'entries', $case[0], $case[1], $case[2], $case[3], $import2);
    } catch (InvalidArgumentException $error) {
        $errorMessage = $error->getMessage();
    }
    $expectedError = $case[4] ?? null;
    libraryUseCheck($errorMessage !== null && ($expectedError === null || $errorMessage === $expectedError)
        && libraryUseRows($db, '1=1') === $beforeInvalid,
        'An invalid write, including a valid first row followed by an invalid row, leaves the complete table unchanged.');
}
$db->getMasterPdo()->exec("CREATE TEMP TRIGGER reject_early_library_use_delete BEFORE DELETE ON library_use_counts BEGIN SELECT RAISE(ABORT, 'delete before validation'); END");
$beforeBatchRefusal = libraryUseRows($db, '1=1');
$batchError = null;
try {
    $writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [
        ['period_start' => '2026-03-01 01:00:00', 'value' => 99],
        ['period_start' => '2026-03-02 00:00:00', 'value' => 100],
    ], $import2);
} catch (InvalidArgumentException $error) {
    $batchError = $error->getMessage();
}
$db->createCommand('DROP TRIGGER reject_early_library_use_delete')->execute();
libraryUseCheck($batchError === 'A row falls outside the requested date range'
    && libraryUseRows($db, '1=1') === $beforeBatchRefusal,
    'The valid-first invalid-second batch raises validation before any delete is issued.');
$beforeEmpty = libraryUseRows($db, '1=1');
$expectedAfterEmpty = array_values(array_filter($beforeEmpty, function ($row) {
    return !($row['source'] === 'occuspace' && $row['metric'] === 'entries' && $row['place_key'] === 'refusal'
        && $row['grain'] === 'hour' && $row['period_start'] >= '2026-03-01 00:00:00'
        && $row['period_start'] < '2026-03-02 00:00:00');
}));
$emptyRowsWritten = $writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [], $import2);
libraryUseCheck($emptyRowsWritten === 0 && libraryUseRows($db, '1=1') === $expectedAfterEmpty,
    'An empty answer returns zero, clears only its range, and preserves the same-place outside-range row and all neighbors.');
$writer->writePeriod('occuspace', 'refusal', 'entries', 'hour', '2026-03-01', '2026-03-01', [
    ['period_start' => '2026-03-01 01:00:00', 'value' => 0],
], $import2);
$zeroRows = libraryUseRows($db, "source = 'occuspace' AND place_key = 'refusal' AND period_start = '2026-03-01 01:00:00'");
libraryUseCheck(count($zeroRows) === 1 && $zeroRows[0]['period_start'] === '2026-03-01 01:00:00'
    && (float)$zeroRows[0]['value'] === 0.0, 'A measured zero is stored as exactly one row at its period.');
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
libraryUseCheck(array_column(libraryUseRows($db, "source = 'occuspace' AND place_key = 'fall-back'"), 'period_start')
    === ['2025-11-02 01:00:00']
    && array_column(libraryUseRows($db, "source = 'occuspace' AND place_key = 'spring-forward'"), 'period_start')
    === ['2026-03-08 01:00:00', '2026-03-08 03:00:00'],
    'Local wall-clock rows preserve the merged November 01:00 and missing March 02:00 timestamps exactly.');

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " library use storage checks failed:\n");
    foreach ($failures as $failure) fwrite(STDERR, ' - ' . $failure . "\n");
    exit(1);
}
echo "PASS: library use count replacement, validation, and wall-clock dates\n";
