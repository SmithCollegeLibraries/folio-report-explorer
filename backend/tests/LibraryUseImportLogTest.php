<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/ApiKeyRedactor.php';
require_once __DIR__ . '/../services/ApiKeyRedactionScanner.php';
require_once __DIR__ . '/../services/ApiKeyRedactionSyntax.php';
require_once __DIR__ . '/../services/ApiKeyRedactionSerialized.php';
require_once __DIR__ . '/../services/LibraryUseImportLog.php';

use app\services\LibraryUseImportLog;
use yii\web\Application;

date_default_timezone_set('UTC');
$app = new Application([
    'id' => 'library-use-import-log-test',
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

$failures = [];
function libraryUseImportLogCheck($condition, string $message): void
{
    global $failures;
    if (!$condition) $failures[] = $message;
}

function libraryUseImportLogCharacterLength(string $value): int
{
    return preg_match_all('/./us', $value, $matches);
}

function libraryUseImportLogTimestampMatchesWindow(string $stored, int $before, int $after): bool
{
    $zone = new \DateTimeZone('America/New_York');
    for ($instant = $before; $instant <= $after; $instant++) {
        $candidate = new \DateTime('@' . $instant);
        $candidate->setTimezone($zone);
        if ($candidate->format('Y-m-d H:i:s') === $stored) return true;
    }
    return false;
}

function libraryUseImportLogFinishFailure($log, $db, string $message): array
{
    $id = $log->start('vea', 'institution', 'backfill', '2026-01-01', '2026-01-02');
    $before = time();
    $log->finishFailed($id, $message);
    $after = time();
    $row = $db->createCommand('SELECT status, error_message, started_at, finished_at FROM library_use_imports WHERE id = :id', [':id' => $id])->queryOne();
    $row['finished_at_matches_window'] = $row['finished_at'] !== null
        && libraryUseImportLogTimestampMatchesWindow($row['finished_at'], $before, $after);
    libraryUseImportLogCheck($row['status'] === 'failed' && $row['finished_at_matches_window'],
        'Each failed import fixture reaches failed status with a New York finish timestamp.');
    return $row;
}

$foreignKeysEnabled = (int)$db->createCommand('PRAGMA foreign_keys')->queryScalar() === 1;
libraryUseImportLogCheck($foreignKeysEnabled, 'The import-log SQLite connection enforces its user foreign key.');

$log = new LibraryUseImportLog($db);
$startBefore = time();
$logId = $log->start('vea', 'institution', 'sync', '2026-01-01', '2026-01-01');
$startAfter = time();
$running = $db->createCommand('SELECT status, started_by_user_id, started_at FROM library_use_imports WHERE id = :id', [':id' => $logId])->queryOne();
$okBefore = time();
$log->finishOk($logId, 0);
$okAfter = time();
$ok = $db->createCommand('SELECT status, rows_written, finished_at FROM library_use_imports WHERE id = :id', [':id' => $logId])->queryOne();
libraryUseImportLogCheck(date_default_timezone_get() === 'UTC'
    && $running['status'] === 'running' && $running['started_by_user_id'] === null
    && libraryUseImportLogTimestampMatchesWindow($running['started_at'], $startBefore, $startAfter)
    && $ok['status'] === 'ok' && (int)$ok['rows_written'] === 0
    && libraryUseImportLogTimestampMatchesWindow($ok['finished_at'], $okBefore, $okAfter),
    'Worker start and successful finish store New York local timestamps with a UTC PHP process timezone.');

$firstRepeatedHour = gmmktime(5, 30, 0, 11, 2, 2025);
$secondRepeatedHour = gmmktime(6, 30, 0, 11, 2, 2025);
libraryUseImportLogCheck(libraryUseImportLogTimestampMatchesWindow('2025-11-02 01:30:00', $firstRepeatedHour, $firstRepeatedHour)
    && libraryUseImportLogTimestampMatchesWindow('2025-11-02 01:30:00', $secondRepeatedHour, $secondRepeatedHour),
    'Timestamp checking accepts both UTC instants that format as the repeated New York 01:30.');

$redactionCases = [
    ['Bearer x', '[REDACTED]'], ['Bearer <x>', '[REDACTED]'], ['Bearer "x"', '[REDACTED]'],
    ["Bearer 'x'", '[REDACTED]'], ['Bearer abc123==', '[REDACTED]'], ['Authorization: Bearer x', '[REDACTED]'],
    ['Bearer [REDACTED]<x>', '[REDACTED]'], ['Bearer [REDACTED]]<x>', '[REDACTED]'],
    ['Bearer [REDACTED]"x"', '[REDACTED]'], ["Bearer [REDACTED]'x'", '[REDACTED]'],
    ['Bearer [REDACTED] <x>', '[REDACTED]'], ['Bearer <first second>', '[REDACTED]'],
    ['Bearer "x y"', '[REDACTED]'], ['Bearer a,Bearer <x>', '[REDACTED]'],
    ["Bearer <x>\nnext line survives", "[REDACTED]\nnext line survives"],
];
foreach ($redactionCases as $case) {
    $failed = libraryUseImportLogFinishFailure($log, $db, $case[0]);
    libraryUseImportLogCheck($failed['error_message'] === $case[1],
        'Sensitive phrase stores the exact redacted line result: ' . $case[0]);
}

$sharedRedaction = libraryUseImportLogFinishFailure($log, $db, 'x-api-key: SYNTHETICSECRET');
libraryUseImportLogCheck($sharedRedaction['status'] === 'failed'
    && $sharedRedaction['error_message'] === 'x-api-key: [REDACTED]'
    && strpos($sharedRedaction['error_message'], 'SYNTHETICSECRET') === false,
    'The shared API-key redactor removes an X-Api-Key value from the stored message.');

$long = libraryUseImportLogFinishFailure($log, $db,
    str_repeat('p', 40) . ' Bearer abc123SECRET' . "\nAuthorization: Bearer authSECRET\n" . str_repeat('tail', 600));
libraryUseImportLogCheck($long['status'] === 'failed' && libraryUseImportLogCharacterLength($long['error_message']) === 1000
    && substr_count($long['error_message'], '[REDACTED]') === 2
    && strpos($long['error_message'], 'abc123SECRET') === false && strpos($long['error_message'], 'authSECRET') === false,
    'Both markers in a message longer than 2000 characters are redacted before truncation.');
$suffix = ' ordinary suffix ' . str_repeat('z', 600);
$suffixResult = libraryUseImportLogFinishFailure($log, $db, 'prefix ?api_key=' . str_repeat('S', 1500) . $suffix);
libraryUseImportLogCheck(strpos($suffixResult['error_message'], $suffix) !== false
    && strpos($suffixResult['error_message'], '[REDACTED]') !== false
    && strpos($suffixResult['error_message'], str_repeat('S', 20)) === false,
    'Ordinary suffix text survives because redaction precedes truncation.');

$boundary = libraryUseImportLogFinishFailure($log, $db, str_repeat('a', 999) . 'é' . 'tail');
libraryUseImportLogCheck($boundary['status'] === 'failed' && $boundary['error_message'] === str_repeat('a', 999) . 'é'
    && preg_match('//u', $boundary['error_message']) === 1
    && libraryUseImportLogCharacterLength($boundary['error_message']) === 1000,
    'Character truncation preserves a multibyte character at the 1000-character boundary.');

$malformed = libraryUseImportLogFinishFailure($log, $db, 'retained prefix ' . chr(0xFF) . ' retained suffix');
libraryUseImportLogCheck($malformed['status'] === 'failed' && $malformed['finished_at'] !== null
    && preg_match('//u', $malformed['error_message']) === 1,
    'Malformed UTF-8 is removed or replaced so the failed import and finish time are stored.');

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . count($failures) . " library use import-log checks failed:\n");
    foreach ($failures as $failure) fwrite(STDERR, ' - ' . $failure . "\n");
    exit(1);
}
echo "PASS: library use import-log redaction, UTF-8, status, and New York timestamps\n";
