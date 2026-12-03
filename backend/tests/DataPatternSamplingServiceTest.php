<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\commands\DataPatternsController;
use app\services\DataPatternSamplingService;
use app\services\FolioSchemaService;
use app\services\QueryMemoryService;
use yii\console\ExitCode;

final class Ask008aFixtureDb
{
    public $calls = [];
    public $values = [];
    public $errors = [];
    public $limits = [];

    public function createCommand($sql, array $params = [])
    {
        $index = count($this->calls);
        $this->calls[] = ['sql' => $sql, 'params' => $params, 'operation' => 'created'];
        return new Ask008aFixtureCommand($this, $sql, $params, $index);
    }

    public function keyForSql(string $sql): string
    {
        if (preg_match('/FROM\s+([a-z0-9_]+\.[a-z0-9_]+).*?"([a-z0-9_]+)"/is', $sql, $matches)) {
            return $matches[1] . '.' . $matches[2];
        }
        return '';
    }
}

final class Ask008aFixtureCommand
{
    private $db;
    private $sql;
    private $params;
    private $index;

    public function __construct(Ask008aFixtureDb $db, string $sql, array $params, int $index)
    {
        $this->db = $db;
        $this->sql = $sql;
        $this->params = $params;
        $this->index = $index;
    }

    public function queryOne($fetchMode = null)
    {
        if ($fetchMode !== PDO::FETCH_NUM) {
            throw new RuntimeException('queryOne must receive PDO::FETCH_NUM.');
        }
        $this->db->calls[$this->index]['operation'] = 'queryOne';
        $key = $this->db->keyForSql($this->sql);
        if (isset($this->db->errors[$key])) {
            throw new RuntimeException($this->db->errors[$key]);
        }
        foreach ($this->db->values[$key] ?? [] as $value) {
            if ($value !== null) {
                return [$value];
            }
        }
        return false;
    }

    public function queryColumn()
    {
        $this->db->calls[$this->index]['operation'] = 'queryColumn';
        $key = $this->db->keyForSql($this->sql);
        if (strpos($this->sql, 'SELECT DISTINCT') === false) {
            throw new RuntimeException('Unexpected queryColumn SQL.');
        }
        if (isset($this->db->errors[$key])) {
            throw new RuntimeException($this->db->errors[$key]);
        }
        $limit = $this->params[':lim'] ?? null;
        if (!is_int($limit)) {
            throw new RuntimeException('The DISTINCT query must bind an integer limit.');
        }
        $this->db->limits[] = $limit;
        $distinct = [];
        foreach ($this->db->values[$key] ?? [] as $value) {
            if ($value === null) {
                continue;
            }
            if (!in_array($value, $distinct, true)) {
                $distinct[] = $value;
            }
        }
        return array_slice($distinct, 0, $limit);
    }

    public function queryAll(): array
    {
        $this->db->calls[$this->index]['operation'] = 'queryAll';
        if (strpos($this->sql, 'inventory.location__t') === false
            && strpos($this->sql, 'inventory.loclibrary__t') === false
            && strpos($this->sql, 'inventory.loccampus__t') === false) {
            throw new RuntimeException('Unexpected queryAll SQL.');
        }
        return [];
    }
}

class Ask008aTestController extends DataPatternsController
{
    public $output = '';
    public $errors = '';

    public function stdout($string)
    {
        $this->output .= $string;
    }

    public function stderr($string)
    {
        $this->errors .= $string;
    }
}

$failures = [];

function ask008aAssert($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function ask008aCase(string $name, callable $test): void
{
    global $failures;
    try {
        $test();
        fwrite(STDOUT, "PASS: {$name}\n");
    } catch (Throwable $error) {
        $failures[] = $name . ': ' . $error->getMessage();
        fwrite(STDERR, "FAIL: {$name}: " . $error->getMessage() . "\n");
    }
}

function ask008aReadJson(string $path): array
{
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        throw new RuntimeException('Expected a JSON artifact at ' . $path);
    }
    return $data;
}

function ask008aColumns(array $tables): array
{
    $columns = [];
    foreach ($tables as $tableName => $names) {
        foreach ($names as $name => $type) {
            if (is_int($name)) {
                $name = $type;
                $type = 'text';
            }
            $columns[$tableName][] = ['name' => $name, 'type' => $type];
        }
    }
    return $columns;
}

function ask008aGenerate(Ask008aFixtureDb $db, string $path, array $columns, int $limit = 25, ?callable $writer = null): array
{
    $service = new DataPatternSamplingService($db, $path, $writer);
    return $service->generate(
        $columns,
        $limit,
        DataPatternsController::PRIORITY_TABLES,
        DataPatternsController::ENUM_COLUMN_NAMES,
        DataPatternsController::PREFERRED_APPROACHES,
        DataPatternsController::ADDITIONAL_SAMPLE_COLUMNS
    );
}

function ask008aSetSchemaCache(string $property, $value): void
{
    $reflection = new ReflectionProperty(FolioSchemaService::class, $property);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    $reflection->setValue(null, $value);
}

function ask008aTempFiles(string $path): array
{
    $files = glob($path . '.tmp.*');
    return $files === false ? [] : $files;
}

function ask008aRemoveTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                ask008aRemoveTree($path . '/' . $entry);
            }
        }
        rmdir($path);
        return;
    }
    @unlink($path);
}

$root = sys_get_temp_dir() . '/ask008a-' . bin2hex(random_bytes(6));
mkdir($root . '/data', 0775, true);
mkdir($root . '/runtime', 0775, true);
$app = new yii\console\Application([
    'id' => 'ask008a-test',
    'basePath' => $root,
    'vendorPath' => dirname(__DIR__) . '/vendor',
    'runtimePath' => $root . '/runtime',
    'controllerNamespace' => 'app\\commands',
    'components' => [
        'cache' => ['class' => 'yii\\caching\\ArrayCache'],
    ],
    'params' => ['schemaPath' => $root . '/schema.json', 'derivedPath' => $root . '/derived.json'],
]);
$db = new Ask008aFixtureDb();
$app->set('folioDb', $db);
$app->set('db', $db);

$poLineTable = 'orders.po_line__t';
$purchaseOrderTable = 'orders.purchase_order__t';
$otherTable = 'inventory.synthetic__t';
$serviceColumns = ask008aColumns([
    $poLineTable => ['payment_status', 'order_format', 'receipt_status', 'delivery_type'],
    $purchaseOrderTable => ['order_type', 'close_reason__reason'],
    'inventory.holdings_record__t' => ['receipt_status'],
    $otherTable => ['collection_type', 'payload'],
    'users.users__t' => ['status', 'payload'],
]);
$db->values = [
    $poLineTable . '.payment_status' => array_map(function ($i) { return 'payment-' . $i; }, range(0, 25)),
    $poLineTable . '.order_format' => array_map(function ($i) { return 'format-' . $i; }, range(0, 24)),
    $poLineTable . '.receipt_status' => ['', '0', ' trailing '],
    $poLineTable . '.delivery_type' => ['unrelated'],
    $purchaseOrderTable . '.order_type' => ['Ongoing'],
    $purchaseOrderTable . '.close_reason__reason' => ['No longer required'],
    'inventory.holdings_record__t.receipt_status' => ['Open'],
    $otherTable . '.collection_type' => ['unrelated'],
    $otherTable . '.payload' => [' {"synthetic":true}'],
    'users.users__t.status' => ['synthetic-user-status'],
    'users.users__t.payload' => ['{"private":true}'],
];
$serviceArtifact = $root . '/data/service-patterns.json';
file_put_contents($serviceArtifact, json_encode(['tables' => []]));

ask008aCase('DISTINCT limit, completeness flips, exact values, configured pairs, and privacy exclusions', function () use ($db, $serviceArtifact, $serviceColumns, $poLineTable, $purchaseOrderTable, $otherTable) {
    $result = ask008aGenerate($db, $serviceArtifact, $serviceColumns);
    $tables = ask008aReadJson($serviceArtifact)['tables'];
    ask008aAssert($tables[$poLineTable]['sampleComplete']['payment_status'] === false, '26 values must mark the 25-value sample truncated.');
    ask008aAssert(count($tables[$poLineTable]['sampleValues']['payment_status']) === 25, 'Only 25 payment statuses should be stored.');
    ask008aAssert(!in_array('payment-25', $tables[$poLineTable]['sampleValues']['payment_status'], true), 'The sentinel value must be dropped.');
    ask008aAssert($tables[$poLineTable]['sampleComplete']['order_format'] === true, '25 values must be marked complete.');
    ask008aAssert($tables[$poLineTable]['sampleValues']['receipt_status'] === ['', '0', ' trailing '], 'Empty, zero, and trailing-space values must be preserved exactly.');
    ask008aAssert($tables[$purchaseOrderTable]['sampleComplete']['order_type'] === true, 'The purchase order type must be sampled.');
    ask008aAssert($tables[$purchaseOrderTable]['sampleComplete']['close_reason__reason'] === true, 'The close reason must be sampled.');
    ask008aAssert(!isset($tables['inventory.holdings_record__t']['sampleComplete']['receipt_status']), 'Holdings receipt status must not be sampled.');
    ask008aAssert(!isset($tables[$poLineTable]['sampleComplete']['delivery_type']), 'Unrelated type columns must not be sampled.');
    ask008aAssert(isset($tables[$otherTable]['columnWarnings']['payload']), 'The JSON-in-text warning pass must persist a synthetic warning.');
    ask008aAssert($result['jsonTextTableCount'] === 1, 'Only the allowed synthetic JSON column should be detected.');
    ask008aAssert(count(array_filter($db->calls, function ($call) { return strpos($call['sql'], 'users.users__t') !== false; })) === 0, 'Excluded tables must receive no query in either pass.');
    ask008aAssert(!array_filter($db->calls, function ($call) {
        return strpos($call['sql'], 'SELECT DISTINCT') !== false
            && strpos($call['sql'], 'inventory.holdings_record__t') !== false
            && strpos($call['sql'], 'receipt_status') !== false;
    }), 'The non-target receipt status must not receive a DISTINCT query.');
    ask008aAssert(!array_filter($db->calls, function ($call) {
        return strpos($call['sql'], 'SELECT DISTINCT') !== false
            && strpos($call['sql'], 'delivery_type') !== false;
    }), 'An unrelated type column must not receive a DISTINCT query.');
    ask008aAssert(!empty($db->limits) && count(array_unique($db->limits)) === 1 && $db->limits[0] === 26, 'Every default DISTINCT sample must bind sampleLimit + 1.');

    $db->values[$poLineTable . '.payment_status'] = array_map(function ($i) { return 'payment-' . $i; }, range(0, 24));
    $db->values[$poLineTable . '.order_format'] = array_map(function ($i) { return 'format-' . $i; }, range(0, 25));
    ask008aGenerate($db, $serviceArtifact, $serviceColumns);
    $flipped = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert($flipped['sampleComplete']['payment_status'] === true, '26-to-25 refresh must clear a truncated flag.');
    ask008aAssert($flipped['sampleComplete']['order_format'] === false, '25-to-26 refresh must set a truncated flag.');
    ask008aAssert(!in_array('format-25', $flipped['sampleValues']['order_format'], true), 'The new sentinel must be dropped after a refresh.');

    $db->errors[$poLineTable . '.order_format'] = 'synthetic column query failure';
    $beforeFailureValues = $flipped['sampleValues']['order_format'];
    $failure = ask008aGenerate($db, $serviceArtifact, $serviceColumns);
    $afterFailure = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert(!isset($afterFailure['sampleComplete']['order_format']), 'A failed sample must lose its completeness flag.');
    ask008aAssert($afterFailure['sampleValues']['order_format'] === $beforeFailureValues, 'A failed sample must preserve its previous values as a hint.');
    ask008aAssert((bool) array_filter($failure['diagnostics'], function ($line) use ($poLineTable) { return strpos($line, $poLineTable . '.order_format') !== false; }), 'The diagnostic must name the failed table.column.');
    unset($db->errors[$poLineTable . '.order_format']);

    $missingColumnResult = ask008aGenerate($db, $serviceArtifact, ask008aColumns([$poLineTable => ['order_format']]));
    $afterMissingColumn = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert(!isset($afterMissingColumn['sampleComplete']['payment_status']), 'A missing column must lose its old completeness flag.');
    ask008aAssert($afterMissingColumn['sampleValues']['payment_status'] === $flipped['sampleValues']['payment_status'], 'A missing column must retain its previous values as a hint.');
    ask008aAssert((bool) array_filter($missingColumnResult['diagnostics'], function ($line) use ($poLineTable) { return strpos($line, $poLineTable . '.payment_status: column missing') !== false; }), 'The missing-column diagnostic must name the table.column.');

    $missingTableResult = ask008aGenerate($db, $serviceArtifact, [$otherTable => $serviceColumns[$otherTable]]);
    $afterMissingTable = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert(!isset($afterMissingTable['sampleComplete']), 'A missing table must have no completeness flags.');
    ask008aAssert(isset($afterMissingTable['sampleValues']['payment_status']), 'Missing-table samples remain as prompt hints.');
    ask008aAssert((bool) array_filter($missingTableResult['diagnostics'], function ($line) use ($poLineTable) { return strpos($line, $poLineTable . '.payment_status') !== false; }), 'The missing-table diagnostic must name the affected table.column.');

    $zeroColumns = ask008aColumns([$poLineTable => ['payment_status']]);
    $db->values[$poLineTable . '.payment_status'] = [];
    ask008aGenerate($db, $serviceArtifact, $zeroColumns);
    $zero = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert(!isset($zero['sampleValues']['payment_status']) && !isset($zero['sampleComplete']['payment_status']), 'A successful empty sample must remove both column entries.');

    $oneValuePath = $serviceArtifact . '.limit-one';
    file_put_contents($oneValuePath, json_encode(['tables' => []]));
    $db->values[$poLineTable . '.payment_status'] = ['only', 'sentinel'];
    ask008aGenerate($db, $oneValuePath, $zeroColumns, 1);
    $one = ask008aReadJson($oneValuePath)['tables'][$poLineTable];
    ask008aAssert($one['sampleValues']['payment_status'] === ['only'] && $one['sampleComplete']['payment_status'] === false, 'sampleLimit=1 must store one value and detect the sentinel.');
    ask008aAssert(end($db->limits) === 2, 'sampleLimit=1 must bind 2.');

    foreach ([0, -1] as $invalidLimit) {
        $bytes = file_get_contents($serviceArtifact);
        $mtime = filemtime($serviceArtifact);
        $queryCount = count($db->calls);
        try {
            ask008aGenerate($db, $serviceArtifact, $zeroColumns, $invalidLimit);
            throw new RuntimeException('Invalid limit was accepted.');
        } catch (InvalidArgumentException $error) {
        }
        ask008aAssert(count($db->calls) === $queryCount, 'Invalid sampleLimit must fail before any query.');
        ask008aAssert(file_get_contents($serviceArtifact) === $bytes && filemtime($serviceArtifact) === $mtime, 'Invalid sampleLimit must leave bytes and timestamp unchanged.');
    }
});

ask008aCase('curated hints, discovery failure, atomic failures, and destination mode', function () use ($db, $root, $poLineTable) {
    $path = $root . '/data/merge-patterns.json';
    $curated = [
        'folio_source_record.marctab' => ['sampleValues' => ['field' => ['245'], 'sf' => ['a']], 'columnWarnings' => ['manual' => 'Synthetic manual MARC hint.']],
        $poLineTable => ['columnWarnings' => ['manual_note' => 'Synthetic manual warning.'], 'preferredApproach' => ['Synthetic manual preferred approach.']],
    ];
    file_put_contents($path, json_encode(['tables' => $curated]));
    $columns = ask008aColumns([$poLineTable => ['payment_status']]);
    $db->values[$poLineTable . '.payment_status'] = ['Paid'];
    ask008aGenerate($db, $path, $columns);
    ask008aGenerate($db, $path, $columns);
    $tables = ask008aReadJson($path)['tables'];
    ask008aAssert($tables['folio_source_record.marctab']['sampleValues'] === ['field' => ['245'], 'sf' => ['a']], 'Curated field and subfield hints must survive repeated refreshes.');
    ask008aAssert(!isset($tables['folio_source_record.marctab']['sampleComplete']), 'Curated hints must stay unflagged.');
    ask008aAssert($tables[$poLineTable]['columnWarnings']['manual_note'] === 'Synthetic manual warning.', 'Manual warnings must survive refreshes.');
    ask008aAssert(in_array('Synthetic manual preferred approach.', $tables[$poLineTable]['preferredApproach'], true), 'Manual preferred approaches must survive refreshes.');

    $oldBytes = file_get_contents($path);
    $oldTime = filemtime($path);
    $queryCount = count($db->calls);
    try {
        ask008aGenerate($db, $path, []);
        throw new RuntimeException('Empty discovery was accepted.');
    } catch (RuntimeException $error) {
        ask008aAssert(strpos($error->getMessage(), 'no tables') !== false, 'Whole-discovery failure should identify the empty discovery.');
    }
    ask008aAssert(count($db->calls) === $queryCount, 'Whole-discovery failure must not query the database.');
    ask008aAssert(file_get_contents($path) === $oldBytes && filemtime($path) === $oldTime, 'Whole-discovery failure must preserve the artifact and timestamp.');

    $invalidUtf8 = $root . '/data/invalid-utf8.json';
    file_put_contents($invalidUtf8, 'old artifact bytes');
    $db->values[$poLineTable . '.payment_status'] = ["\xB1"];
    try {
        ask008aGenerate($db, $invalidUtf8, $columns);
        throw new RuntimeException('Invalid UTF-8 was published.');
    } catch (RuntimeException $error) {
        ask008aAssert(strpos($error->getMessage(), 'encode') !== false, 'Invalid UTF-8 should fail during JSON encoding.');
    }
    ask008aAssert(file_get_contents($invalidUtf8) === 'old artifact bytes', 'JSON encoding failure must preserve the old artifact.');
    ask008aAssert(ask008aTempFiles($invalidUtf8) === [], 'JSON encoding failure must leave no temp file.');

    $publishFailure = $root . '/data/publish-failure.json';
    file_put_contents($publishFailure, 'old artifact bytes');
    $db->values[$poLineTable . '.payment_status'] = ['Synthetic value'];
    $writer = function ($temporaryPath, $contents) {
        return file_put_contents($temporaryPath, substr($contents, 0, 10));
    };
    try {
        ask008aGenerate($db, $publishFailure, $columns, 25, $writer);
        throw new RuntimeException('Short publish was accepted.');
    } catch (RuntimeException $error) {
        ask008aAssert(strpos($error->getMessage(), 'complete') !== false, 'Short writes must fail the full-byte-count check.');
    }
    ask008aAssert(file_get_contents($publishFailure) === 'old artifact bytes', 'Publish failure must preserve the old artifact byte-for-byte.');
    ask008aAssert(ask008aTempFiles($publishFailure) === [], 'Publish failure must remove its temp file.');

    chmod($path, 0640);
    $db->values[$poLineTable . '.payment_status'] = ['Paid', 'Open'];
    ask008aGenerate($db, $path, $columns);
    ask008aAssert((fileperms($path) & 0777) === 0640, 'Successful atomic replacement must keep the prior mode.');

    $newArtifact = $root . '/data/new-artifact.json';
    ask008aGenerate($db, $newArtifact, $columns);
    ask008aAssert((fileperms($newArtifact) & 0777) === 0644, 'A new artifact must be published with mode 0644.');
});

ask008aCase('command aliases, fresh-run skip, forced location refresh, show statuses, and schema loader fingerprints', function () use ($app, $db, $root, $poLineTable) {
    $patternPath = Yii::getAlias('@app/data/data_patterns.json');
    $locationPath = Yii::getAlias('@app/data/location_reference_cache.json');
    $db->calls = [];
    file_put_contents($patternPath, json_encode([
        '_discovered_at' => date('c'),
        'tables' => [],
    ]));
    $fresh = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($fresh->actionGenerate() === ExitCode::OK, 'A fresh unforced command should return success.');
    ask008aAssert($db->calls === [], 'A fresh unforced command must issue no database commands.');

    $commandColumns = ask008aColumns([$poLineTable => ['payment_status']]);
    ask008aSetSchemaCache('discoveredColumns', $commandColumns);
    $db->values[$poLineTable . '.payment_status'] = ['Open'];
    $forced = new Ask008aTestController('data-patterns', $app);
    $forced->force = true;
    ask008aAssert($forced->actionGenerate() === ExitCode::OK, 'Forced generation should succeed with a synthetic database.');
    $generated = ask008aReadJson($patternPath);
    ask008aAssert($generated['tables'][$poLineTable]['sampleComplete']['payment_status'] === true, 'The command must publish the new completeness format.');
    ask008aAssert(is_file($locationPath), 'Forced generation must also refresh the location-reference cache.');
    ask008aAssert(count(array_filter($db->calls, function ($call) { return $call['operation'] === 'queryAll'; })) === 3, 'Forced generation must run all three location hierarchy queries.');

    $show = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($show->actionShow() === ExitCode::OK && strpos($show->output, 'payment_status (complete)') !== false, 'show must print complete status for a full sample.');
    $showData = ask008aReadJson($patternPath);
    $showData['tables'][$poLineTable]['sampleComplete']['payment_status'] = false;
    $showData['tables'][$poLineTable]['sampleComplete']['unknown_value'] = null;
    $showData['tables'][$poLineTable]['sampleValues']['unknown_value'] = ['synthetic'];
    file_put_contents($patternPath, json_encode($showData));
    $show = new Ask008aTestController('data-patterns', $app);
    $show->actionShow();
    ask008aAssert(strpos($show->output, 'payment_status (truncated)') !== false && strpos($show->output, 'unknown_value (unknown)') !== false, 'show must print truncated and unknown statuses.');

    $beforeEncodingFailure = file_get_contents($patternPath);
    $beforeEncodingTime = filemtime($patternPath);
    $db->values[$poLineTable . '.payment_status'] = ["\xB1"];
    $badEncoding = new Ask008aTestController('data-patterns', $app);
    $badEncoding->force = true;
    ask008aAssert($badEncoding->actionGenerate() !== ExitCode::OK, 'Invalid UTF-8 must make the command fail.');
    ask008aAssert(file_get_contents($patternPath) === $beforeEncodingFailure && filemtime($patternPath) === $beforeEncodingTime, 'A command publish failure must preserve old artifact bytes and timestamp.');
    $db->values[$poLineTable . '.payment_status'] = ['Open'];

    $beforeDiscoveryFailure = file_get_contents($patternPath);
    $beforeDiscoveryTime = filemtime($patternPath);
    ask008aSetSchemaCache('discoveredColumns', []);
    $db->calls = [];
    $failedDiscovery = new Ask008aTestController('data-patterns', $app);
    $failedDiscovery->force = true;
    ask008aAssert($failedDiscovery->actionGenerate() !== ExitCode::OK, 'Empty whole-schema discovery must fail the command.');
    ask008aAssert(file_get_contents($patternPath) === $beforeDiscoveryFailure && filemtime($patternPath) === $beforeDiscoveryTime, 'Failed command discovery must preserve artifact bytes and timestamp.');

    $invalidController = new Ask008aTestController('data-patterns', $app);
    $invalidController->force = true;
    $invalidController->sampleLimit = 0;
    $beforeInvalid = file_get_contents($patternPath);
    ask008aAssert($invalidController->actionGenerate() !== ExitCode::OK, 'The command must reject sampleLimit=0.');
    ask008aAssert($db->calls === [] && file_get_contents($patternPath) === $beforeInvalid, 'Invalid command limit must fail before queries or file changes.');

    ask008aSetSchemaCache('schema', ['metadata' => ['version' => 'ask008a'], 'tables' => [], 'relationships' => []]);
    ask008aSetSchemaCache('derived', ['tables' => []]);
    ask008aSetSchemaCache('metadbMap', []);
    ask008aSetSchemaCache('discoveredMap', []);
    ask008aSetSchemaCache('discoveredColumns', []);
    ask008aSetSchemaCache('discoveredSubtables', []);
    ask008aSetSchemaCache('domainHints', []);
    $assertEmptyPrompt = function (string $label) {
        $prompt = FolioSchemaService::buildSchemaContext('synthetic prompt');
        ask008aAssert(strpos($prompt, '--- COLUMN TYPE WARNINGS & SAMPLE VALUES ---') === false, $label . ' must produce empty pattern guidance.');
    };

    file_put_contents($patternPath, '{');
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'Invalid JSON must load as empty prompt guidance.');
    $assertEmptyPrompt('Invalid JSON');
    $corruptShow = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($corruptShow->actionShow() !== ExitCode::OK && strpos($corruptShow->errors, 'Failed to parse') !== false, 'show must report corrupt JSON as an error.');
    unlink($patternPath);
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'A missing pattern file must load as empty guidance.');
    $assertEmptyPrompt('Missing pattern file');
    file_put_contents($patternPath, '{"tables":[]}');
    chmod($patternPath, 0000);
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'An unreadable pattern file must load as empty guidance.');
    $assertEmptyPrompt('Unreadable pattern file');
    chmod($patternPath, 0600);
    file_put_contents($patternPath, json_encode(['tables' => 'bad']));
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'Non-array tables must load as empty guidance.');
    $assertEmptyPrompt('Non-array tables');
    $sampleList = ['ASK008A_DISTINCTIVE_SAMPLE'];
    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => $sampleList], 'sampleComplete' => ['payment_status' => true]],
    ]]));
    $raw = FolioSchemaService::loadDataPatterns();
    ask008aAssert($raw[$poLineTable]['sampleValues']['payment_status'] === $sampleList && $raw[$poLineTable]['sampleComplete']['payment_status'] === true, 'The raw loader must return the full value list and boolean.');
    $promptComplete = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintComplete = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert(strpos($promptComplete, 'ASK008A_DISTINCTIVE_SAMPLE') !== false, 'Prompt must include the distinctive sample value.');
    ask008aAssert(strpos($promptComplete, 'sampleComplete') === false, 'Completeness metadata must never appear in prompt text.');

    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => $sampleList], 'sampleComplete' => ['payment_status' => false]],
    ]]));
    $promptTruncated = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintTruncated = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert($promptComplete === $promptTruncated && $fingerprintComplete === $fingerprintTruncated, 'Flipping only sampleComplete must not change prompt text or direct-reuse fingerprint.');

    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => ['ASK008A_CHANGED_SAMPLE']], 'sampleComplete' => ['payment_status' => false]],
    ]]));
    $promptChanged = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintChanged = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert($promptChanged !== $promptTruncated && $fingerprintChanged !== $fingerprintTruncated, 'Changing a displayed sample value must change both prompt and fingerprint.');
});

ask008aRemoveTree($root);

if (!empty($failures)) {
    fwrite(STDERR, "DataPatternSamplingServiceTest failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "DataPatternSamplingServiceTest passed\n";
