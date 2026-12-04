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
    public $distinctErrors = [];
    public $limits = [];
    public $failedLocationQueries = 0;

    public function createCommand($sql = null, array $params = [])
    {
        $index = count($this->calls);
        if ($sql !== null) {
            $sql = preg_replace_callback('/\[\[([^\]]+)\]\]/', function ($matches) { return '"' . $matches[1] . '"'; }, $sql);
        }
        $this->calls[] = ['sql' => $sql, 'params' => $params, 'operation' => 'created'];
        return new Ask008aFixtureCommand($this, $sql, $params, $index);
    }

    public function keyForSql(string $sql): string
    {
        if (preg_match('/SELECT(?:\s+DISTINCT)?\s+"((?:[^"]|"")+)"\s+FROM\s+"((?:[^"]|"")+)"\."((?:[^"]|"")+)".*?WHERE\s+"((?:[^"]|"")+)"/is', $sql, $matches)) {
            $selected = str_replace('""', '"', $matches[1]);
            $schema = str_replace('""', '"', $matches[2]);
            $table = str_replace('""', '"', $matches[3]);
            $filtered = str_replace('""', '"', $matches[4]);
            if ($selected !== $filtered) {
                throw new RuntimeException('The selected column must match the filtered column.');
            }
            return $schema . '.' . $table . '.' . $filtered;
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

    public function __construct(Ask008aFixtureDb $db, ?string $sql, array $params, int $index)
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
        if (!preg_match('/WHERE\s+"(?:[^"]|"")+"\s+IS\s+NOT\s+NULL/i', $this->sql)
            || !preg_match('/LIMIT\s+:lim\s*$/i', trim($this->sql))) {
            throw new RuntimeException('The sample SQL must filter NULLs and use LIMIT :lim.');
        }
        if (isset($this->db->errors[$key])) {
            throw new RuntimeException($this->db->errors[$key]);
        }
        if (isset($this->db->distinctErrors[$key])) {
            throw new RuntimeException($this->db->distinctErrors[$key]);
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
        if ($this->db->failedLocationQueries > 0) {
            $this->db->failedLocationQueries--;
            throw new RuntimeException('Synthetic location query failure.');
        }
        if (strpos($this->sql, 'inventory.location__t') === false
            && strpos($this->sql, 'inventory.loclibrary__t') === false
            && strpos($this->sql, 'inventory.loccampus__t') === false) {
            throw new RuntimeException('Unexpected queryAll SQL.');
        }
        return [];
    }

    public function execute()
    {
        $this->db->calls[$this->index]['operation'] = 'execute';
        return 0;
    }

    public function setRawSql($sql)
    {
        $this->sql = $sql;
        $this->db->calls[$this->index]['sql'] = $sql;
        return $this;
    }

    public function bindValue($name, $value)
    {
        $this->params[$name] = $value;
        $this->db->calls[$this->index]['params'][$name] = $value;
        return $this;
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

class Ask008aExcludedPriorityService extends DataPatternSamplingService
{
    protected function priorityTables(): array
    {
        $tables = parent::priorityTables();
        $tables[] = 'users.Users__t';
        return $tables;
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
    $locationPath = $path . '.location-cache';
    $service = new DataPatternSamplingService($db, $path, $locationPath, $writer);
    $sampling = $service->sample($columns, $limit);
    $sampling['diagnostics'] = array_merge($sampling['diagnostics'], $service->missingSampleDiagnostics($sampling));
    return $service->publish($sampling, [
        '_discovered_at' => date('c'),
        '_total' => 0,
        'references' => [],
    ]);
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
    $otherTable => ['collection_type', 'payload', '245'],
    'users.users__t' => ['status', 'payload'],
]);
$db->values = [
    $poLineTable . '.payment_status' => array_map(function ($i) { return 'payment-' . $i; }, range(0, 25)),
    $poLineTable . '.order_format' => array_merge([null], array_map(function ($i) { return 'format-' . $i; }, range(0, 24))),
    $poLineTable . '.receipt_status' => ['', '0', ' trailing '],
    $poLineTable . '.delivery_type' => ['unrelated'],
    $purchaseOrderTable . '.order_type' => ['Ongoing'],
    $purchaseOrderTable . '.close_reason__reason' => ['No longer required'],
    'inventory.holdings_record__t.receipt_status' => ['Open'],
    $otherTable . '.collection_type' => ['unrelated'],
    $otherTable . '.payload' => [' {"synthetic":true}'],
    $otherTable . '.245' => ['{"synthetic":true}'],
    'users.users__t.status' => ['synthetic-user-status'],
    'users.users__t.payload' => ['{"private":true}'],
];
$serviceArtifact = $root . '/data/service-patterns.json';
file_put_contents($serviceArtifact, json_encode(['tables' => [
    'inventory.holdings_record__t' => [
        'sampleValues' => ['receipt_status' => ['synthetic-old-hint']],
        'sampleComplete' => ['receipt_status' => true],
    ],
]]));

ask008aCase('DISTINCT limit, completeness flips, exact values, configured pairs, and privacy exclusions', function () use ($db, $serviceArtifact, $serviceColumns, $poLineTable, $purchaseOrderTable, $otherTable) {
    $result = ask008aGenerate($db, $serviceArtifact, $serviceColumns);
    $tables = ask008aReadJson($serviceArtifact)['tables'];
    ask008aAssert($db->calls[0]['sql'] === 'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'
        && $db->calls[0]['operation'] === 'execute', 'The first sampling-related DB command must set the session read-only.');
    ask008aAssert(count(array_filter($db->calls, function ($call) { return $call['sql'] === 'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'; })) === 1,
        'Read-only mode should be set once for this sampling session.');
    ask008aAssert($tables[$poLineTable]['sampleComplete']['payment_status'] === false, '26 values must mark the 25-value sample truncated.');
    ask008aAssert(count($tables[$poLineTable]['sampleValues']['payment_status']) === 25, 'Only 25 payment statuses should be stored.');
    ask008aAssert(!in_array('payment-25', $tables[$poLineTable]['sampleValues']['payment_status'], true), 'The sentinel value must be dropped.');
    ask008aAssert($tables[$poLineTable]['sampleComplete']['order_format'] === true, '25 values must be marked complete.');
    ask008aAssert(count($tables[$poLineTable]['sampleValues']['order_format']) === 25, 'A NULL plus 25 distinct values must store exactly the 25 non-NULL values.');
    ask008aAssert($tables[$poLineTable]['sampleValues']['receipt_status'] === ['', '0', ' trailing '], 'Empty, zero, and trailing-space values must be preserved exactly.');
    ask008aAssert($tables[$poLineTable]['sampleComplete']['receipt_status'] === true, 'PO-line receipt status should be complete.');
    ask008aAssert($tables[$purchaseOrderTable]['sampleComplete']['order_type'] === true, 'The purchase order type must be sampled.');
    ask008aAssert($tables[$purchaseOrderTable]['sampleComplete']['close_reason__reason'] === true, 'The close reason must be sampled.');
    ask008aAssert($result['sampledColumns'] === 5, 'The operator summary must count successful samples.');
    ask008aAssert(!isset($tables['inventory.holdings_record__t']['sampleComplete']['receipt_status']), 'Holdings receipt status must not be sampled.');
    ask008aAssert($tables['inventory.holdings_record__t']['sampleValues']['receipt_status'] === ['synthetic-old-hint'], 'Old ineligible sample values remain hints after their flags are cleared.');
    ask008aAssert(!isset($tables[$poLineTable]['sampleComplete']['delivery_type']), 'Unrelated type columns must not be sampled.');
    ask008aAssert(isset($tables[$otherTable]['columnWarnings']['payload']), 'The JSON-in-text warning pass must persist a synthetic warning.');
    ask008aAssert($result['jsonTextTableCount'] === 1, 'Only the allowed synthetic JSON column should be detected.');
    ask008aAssert(count(array_filter($db->calls, function ($call) { return strpos($call['sql'], '"users"."users__t"') !== false; })) === 0, 'Excluded tables must receive no query in either pass.');
    ask008aAssert(!array_filter($db->calls, function ($call) {
        return strpos($call['sql'], 'SELECT DISTINCT') !== false
            && strpos($call['sql'], '"inventory"."holdings_record__t"') !== false
            && strpos($call['sql'], 'receipt_status') !== false;
    }), 'The non-target receipt status must not receive a DISTINCT query.');
    ask008aAssert(!array_filter($db->calls, function ($call) {
        return strpos($call['sql'], 'SELECT DISTINCT') !== false
            && strpos($call['sql'], 'delivery_type') !== false;
    }), 'An unrelated type column must not receive a DISTINCT query.');
    ask008aAssert(!empty($db->limits) && count(array_unique($db->limits)) === 1 && $db->limits[0] === 26, 'Every default DISTINCT sample must bind sampleLimit + 1.');

    $db->errors[$otherTable . '.payload'] = 'Synthetic JSON probe failure.';
    $firstPassFailure = ask008aGenerate($db, $serviceArtifact, $serviceColumns);
    ask008aAssert((bool) array_filter($firstPassFailure['diagnostics'], function ($line) use ($otherTable) {
        return strpos($line, $otherTable . '.payload:') === 0;
    }), 'A failed first-pass probe diagnostic must name its table.column.');
    unset($db->errors[$otherTable . '.payload']);

    $excludedDb = new Ask008aFixtureDb();
    $excludedService = new Ask008aExcludedPriorityService($excludedDb, $serviceArtifact . '.excluded', $serviceArtifact . '.excluded-location');
    $excludedColumns = ask008aColumns(['users.Users__t' => ['status', 'payload']]);
    $excludedService->sample($excludedColumns, 25);
    ask008aAssert($excludedDb->calls === [], 'Mixed-case excluded table in discovery and the priority list must receive no commands.');

    $policyDb = new Ask008aFixtureDb();
    $policyService = new DataPatternSamplingService($policyDb, $serviceArtifact . '.policy', $serviceArtifact . '.policy-location');
    $blocked = $policyService->sample(ask008aColumns(['users.departments__t' => ['status']]), 25);
    ask008aAssert($policyDb->calls === [], 'The shared LDP table policy must block users.departments__t before command creation.');
    ask008aAssert((bool) array_filter($blocked['diagnostics'], function ($line) { return strpos($line, 'users.departments__t.status:') === 0; }), 'A blocked sampling statement must name its column in diagnostics.');

    $bracketDb = new Ask008aFixtureDb();
    $bracketTable = 'inventory.synthetic__t';
    $bracketDb->values[$bracketTable . '.[[status]]'] = ['{"synthetic":true}'];
    $bracketService = new DataPatternSamplingService($bracketDb, $serviceArtifact . '.bracket', $serviceArtifact . '.bracket-location');
    $bracketService->sample(ask008aColumns([$bracketTable => ['[[status]]']]), 25);
    ask008aAssert(count($bracketDb->calls) === 2 && $bracketDb->calls[0]['sql'] === 'SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY'
        && strpos($bracketDb->calls[1]['sql'], '"[[status]]"') !== false,
        'setRawSql must keep a bracketed identifier intact in the final command text.');

    $emptyGuidancePath = $serviceArtifact . '.empty-guidance';
    $emptyGuidanceDb = new Ask008aFixtureDb();
    $emptyGuidanceDb->values['inventory.holdings_record__t.receipt_status'] = ['Open'];
    ask008aGenerate($emptyGuidanceDb, $emptyGuidancePath, ask008aColumns([
        'inventory.holdings_record__t' => ['receipt_status'],
    ]));
    $emptyGuidance = ask008aReadJson($emptyGuidancePath)['tables'];
    ask008aAssert(!isset($emptyGuidance['inventory.holdings_record__t']), 'A table with no sample or warning guidance must not be emitted.');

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
    ask008aAssert($failure['sampledColumns'] === 4, 'A failed second-pass query must not increase the successful sample count.');
    unset($db->errors[$poLineTable . '.order_format']);

    $missingColumnResult = ask008aGenerate($db, $serviceArtifact, ask008aColumns([$poLineTable => ['order_format']]));
    $afterMissingColumn = ask008aReadJson($serviceArtifact)['tables'][$poLineTable];
    ask008aAssert(!isset($afterMissingColumn['sampleComplete']['payment_status']), 'A missing column must lose its old completeness flag.');
    ask008aAssert($afterMissingColumn['sampleValues']['payment_status'] === $flipped['sampleValues']['payment_status'], 'A missing column must retain its previous values as a hint.');
    ask008aAssert((bool) array_filter($missingColumnResult['diagnostics'], function ($line) use ($poLineTable) { return strpos($line, $poLineTable . '.payment_status: column missing') !== false; }), 'The missing-column diagnostic must name the table.column.');

    $beforeMissingTable = ask008aReadJson($serviceArtifact);
    $beforeMissingTable['tables'][$poLineTable]['sampleComplete']['payment_status'] = true;
    file_put_contents($serviceArtifact, json_encode($beforeMissingTable));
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

ask008aCase('curated hints, discovery failure, atomic failures, and destination mode', function () use ($db, $root, $poLineTable, $otherTable) {
    $path = $root . '/data/merge-patterns.json';
    $curated = [
        'folio_source_record.marctab' => ['sampleValues' => ['field' => ['245'], 'sf' => ['a']], 'columnWarnings' => ['manual' => 'Synthetic manual MARC hint.']],
        $poLineTable => ['preferredApproach' => ['Synthetic manual preferred approach.']],
        $otherTable => ['columnWarnings' => ['payload' => 'Synthetic manual JSON warning.', '245' => 'Synthetic curated numeric-key warning.']],
        'circulation.audit_loan__t' => ['preferredApproach' => ['Synthetic curated audit wording.']],
    ];
    file_put_contents($path, json_encode(['tables' => $curated]));
    $columns = ask008aColumns([$poLineTable => ['payment_status'], $otherTable => ['payload', '245']]);
    $db->values[$poLineTable . '.payment_status'] = ['Paid'];
    ask008aGenerate($db, $path, $columns);
    ask008aGenerate($db, $path, $columns);
    $tables = ask008aReadJson($path)['tables'];
    ask008aAssert($tables['folio_source_record.marctab']['sampleValues'] === ['field' => ['245'], 'sf' => ['a']], 'Curated field and subfield hints must survive repeated refreshes.');
    ask008aAssert(!isset($tables['folio_source_record.marctab']['sampleComplete']), 'Curated hints must stay unflagged.');
    ask008aAssert($tables[$otherTable]['columnWarnings']['payload'] === 'Synthetic manual JSON warning.', 'A generated warning must not overwrite a curated warning on the detected JSON column.');
    ask008aAssert(isset($tables[$otherTable]['columnWarnings'][245]) && $tables[$otherTable]['columnWarnings'][245] === 'Synthetic curated numeric-key warning.'
        && !isset($tables[$otherTable]['columnWarnings'][0]), 'A curated numeric-key warning must win without reindexing its column name.');
    ask008aAssert($tables['circulation.audit_loan__t']['preferredApproach'] === ['Synthetic curated audit wording.'], 'Curated baseline wording must override the built-in approach.');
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

    $baselinePath = $root . '/data/clean-rebuild.json';
    $baselineResult = ask008aGenerate($db, $baselinePath, $columns);
    $baseline = ask008aReadJson($baselinePath)['tables']['circulation.audit_loan__t']['preferredApproach'];
    ask008aAssert(in_array('PREFERRED for all circulation counts and statistics. One row per loan action.', $baseline, true), 'A clean rebuild must include the baseline audit-loan approach.');
    ask008aAssert((bool) array_filter($baselineResult['diagnostics'], function ($line) use ($poLineTable) {
        return strpos($line, $poLineTable . '.order_format: column missing') === 0;
    }), 'A clean rebuild must diagnose a configured pair that is absent from discovery.');

    $emptyPreferredPath = $root . '/data/empty-preferred.json';
    file_put_contents($emptyPreferredPath, json_encode(['tables' => ['circulation.audit_loan__t' => ['preferredApproach' => []]]]));
    ask008aGenerate($db, $emptyPreferredPath, $columns);
    ask008aGenerate($db, $emptyPreferredPath, $columns);
    $emptyPreferred = ask008aReadJson($emptyPreferredPath)['tables']['circulation.audit_loan__t']['preferredApproach'];
    ask008aAssert($emptyPreferred === [], 'An explicit empty preferredApproach must survive repeated refreshes.');

    $numericPath = $root . '/data/numeric-column.json';
    $numericService = new DataPatternSamplingService($db, $numericPath, $numericPath . '.location-cache');
    $numericService->publish([
        'diagnostics' => [], 'eligibleNames' => [], 'discoveredNames' => [], 'discoveredTables' => [],
        'jsonTextTables' => [], 'sampleResults' => [$poLineTable => ['0' => ['values' => ['synthetic value'], 'complete' => true]]],
        'warnings' => [$poLineTable => ['0' => 'Synthetic numeric-column warning.']],
    ], ['references' => []]);
    $numericDecoded = json_decode(file_get_contents($numericPath));
    $numericEntry = $numericDecoded->tables->{$poLineTable};
    ask008aAssert(is_object($numericEntry->sampleValues) && is_object($numericEntry->sampleComplete)
        && is_object($numericEntry->columnWarnings), 'Numeric-only column-name maps must encode as JSON objects.');
    ask008aAssert(is_array($numericEntry->sampleValues->{'0'}) && $numericEntry->sampleValues->{'0'} === ['synthetic value'],
        'The sample value list under a numeric column name must remain a JSON array.');

    $publishFailure = $root . '/data/publish-failure.json';
    file_put_contents($publishFailure, json_encode(['tables' => []]));
    $oldLocation = json_encode(['references' => ['synthetic-old-location']]);
    file_put_contents($publishFailure . '.location-cache', $oldLocation);
    $db->values[$poLineTable . '.payment_status'] = ['Synthetic value'];
    $writer = function ($temporaryPath, $contents) use ($publishFailure) {
        if (strpos($temporaryPath, $publishFailure . '.location-cache.tmp.') !== false) {
            return file_put_contents($temporaryPath, $contents);
        }
        return file_put_contents($temporaryPath, substr($contents, 0, 10));
    };
    try {
        ask008aGenerate($db, $publishFailure, $columns, 25, $writer);
        throw new RuntimeException('Short publish was accepted.');
    } catch (RuntimeException $error) {
        ask008aAssert(strpos($error->getMessage(), 'complete') !== false, 'Short writes must fail the full-byte-count check.');
    }
    ask008aAssert(file_get_contents($publishFailure) === json_encode(['tables' => []]), 'Publish failure must preserve the old artifact byte-for-byte.');
    ask008aAssert(file_get_contents($publishFailure . '.location-cache') === $oldLocation, 'A second-file staging failure must leave the old location cache intact.');
    ask008aAssert(ask008aTempFiles($publishFailure) === [] && ask008aTempFiles($publishFailure . '.location-cache') === [], 'Publish failure must remove temporary files.');

    chmod($path, 01750);
    $db->values[$poLineTable . '.payment_status'] = ['Paid', 'Open'];
    ask008aGenerate($db, $path, $columns);
    clearstatcache(true, $path);
    ask008aAssert((fileperms($path) & 07777) === 01750, 'Successful atomic replacement must keep all prior permission bits.');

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
    ask008aAssert(strpos($forced->output, 'Sampled columns: 1') !== false, 'The generate command must retain its operator sample count.');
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

    $stalePatterns = json_encode(['_discovered_at' => date('c', time() - 90000), 'tables' => [
        $poLineTable => ['sampleValues' => ['order_format' => ['synthetic old format']]],
    ]]);
    $oldLocation = json_encode(['_discovered_at' => 'synthetic old location cache', 'references' => []]);
    file_put_contents($patternPath, $stalePatterns);
    file_put_contents($locationPath, $oldLocation);
    $oldPatternsTime = filemtime($patternPath);
    $oldLocationTime = filemtime($locationPath);
    $db->failedLocationQueries = 1;
    $db->distinctErrors[$poLineTable . '.payment_status'] = 'Synthetic sample failure before location refresh.';
    $db->calls = [];
    $failedLocation = new Ask008aTestController('data-patterns', $app);
    $failedLocation->force = true;
    ask008aAssert($failedLocation->actionGenerate() !== ExitCode::OK, 'A failed location refresh must fail generation.');
    ask008aAssert(strpos($failedLocation->errors, $poLineTable . '.payment_status:') !== false, 'Scan diagnostics must be printed even when a later location query fails.');
    $missingPosition = strpos($failedLocation->errors, $poLineTable . '.order_format: column missing');
    $locationErrorPosition = strpos($failedLocation->errors, 'Synthetic location query failure.');
    ask008aAssert($missingPosition !== false && $locationErrorPosition !== false && $missingPosition < $locationErrorPosition,
        'A missing previously sampled column must be printed before a later location failure.');
    clearstatcache(true, $patternPath);
    clearstatcache(true, $locationPath);
    ask008aAssert(file_get_contents($patternPath) === $stalePatterns && filemtime($patternPath) === $oldPatternsTime, 'Failed location refresh must preserve data_patterns.json bytes and timestamp.');
    ask008aAssert(file_get_contents($locationPath) === $oldLocation && filemtime($locationPath) === $oldLocationTime, 'Failed location refresh must preserve location cache bytes and timestamp.');
    $samplesBeforeRetry = count(array_filter($db->calls, function ($call) { return strpos($call['sql'], 'SELECT DISTINCT') === 0; }));
    unset($db->distinctErrors[$poLineTable . '.payment_status']);
    $retry = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($retry->actionGenerate() === ExitCode::OK, 'An unforced retry after location failure must run and succeed.');
    $samplesAfterRetry = count(array_filter($db->calls, function ($call) { return strpos($call['sql'], 'SELECT DISTINCT') === 0; }));
    ask008aAssert($samplesAfterRetry > $samplesBeforeRetry, 'The unforced retry must sample again after the failed refresh.');

    $beforeBadOption = file_get_contents($patternPath);
    $beforeBadOptionLocation = file_get_contents($locationPath);
    $beforeBadOptionTime = filemtime($patternPath);
    $beforeBadOptionLocationTime = filemtime($locationPath);
    ask008aSetSchemaCache('discoveredColumns', null);
    ask008aSetSchemaCache('discoveredMap', null);
    $db->calls = [];
    $badOption = $app->runAction('data-patterns/generate', ['sampleLimit' => '2junk']);
    ask008aAssert($badOption !== ExitCode::OK, 'Yii action dispatch must reject a malformed raw sampleLimit.');
    ask008aAssert($db->calls === [], 'Malformed sampleLimit must fail before schema discovery or sampling.');
    clearstatcache(true, $patternPath);
    clearstatcache(true, $locationPath);
    ask008aAssert(file_get_contents($patternPath) === $beforeBadOption && filemtime($patternPath) === $beforeBadOptionTime, 'Malformed sampleLimit must not write data_patterns.json.');
    ask008aAssert(file_get_contents($locationPath) === $beforeBadOptionLocation && filemtime($locationPath) === $beforeBadOptionLocationTime, 'Malformed sampleLimit must not write the location cache.');

    $db->calls = [];
    $bareFlag = $app->runAction('data-patterns/generate', ['sampleLimit' => true]);
    ask008aAssert($bareFlag !== ExitCode::OK && $db->calls === [], 'A valueless --sampleLimit must fail before discovery or sampling.');
    ask008aAssert(file_get_contents($patternPath) === $beforeBadOption && file_get_contents($locationPath) === $beforeBadOptionLocation, 'A valueless --sampleLimit must not write either artifact.');

    ask008aSetSchemaCache('discoveredColumns', $commandColumns);
    ask008aSetSchemaCache('discoveredMap', null);

    $db->limits = [];
    $largeLimit = $app->runAction('data-patterns/generate', ['sampleLimit' => '1001', 'force' => true]);
    ask008aAssert($largeLimit === ExitCode::OK && end($db->limits) === 1002, 'A positive sampleLimit above 1000 must be accepted and bind its increment.');

    $corruptCommandBytes = json_encode(['_discovered_at' => date('c'), 'tables' => [$poLineTable => 'bad']]);
    file_put_contents($patternPath, $corruptCommandBytes);
    $validLocationBytes = file_get_contents($locationPath);
    $corruptCommandTime = filemtime($patternPath);
    $validLocationTime = filemtime($locationPath);
    $db->calls = [];
    $corruptCommand = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($corruptCommand->actionGenerate() !== ExitCode::OK, 'An existing corrupt artifact must make command generation fail.');
    ask008aAssert((bool) array_filter($db->calls, function ($call) { return $call['operation'] === 'queryColumn'; }), 'A fresh but malformed artifact must not count as fresh.');
    clearstatcache(true, $patternPath);
    clearstatcache(true, $locationPath);
    ask008aAssert(file_get_contents($patternPath) === $corruptCommandBytes && filemtime($patternPath) === $corruptCommandTime, 'Corrupt merge input must remain unchanged by the command.');
    ask008aAssert(file_get_contents($locationPath) === $validLocationBytes && filemtime($locationPath) === $validLocationTime, 'Corrupt merge input must leave the location cache unchanged.');
    file_put_contents($patternPath, $beforeBadOption);

    $beforeEncodingFailure = file_get_contents($patternPath);
    $beforeEncodingTime = filemtime($patternPath);
    $beforeEncodingLocation = file_get_contents($locationPath);
    $beforeEncodingLocationTime = filemtime($locationPath);
    $db->values[$poLineTable . '.payment_status'] = ["\xB1"];
    $badEncoding = new Ask008aTestController('data-patterns', $app);
    $badEncoding->force = true;
    ask008aAssert($badEncoding->actionGenerate() !== ExitCode::OK, 'Invalid UTF-8 must make the command fail.');
    ask008aAssert(file_get_contents($patternPath) === $beforeEncodingFailure && filemtime($patternPath) === $beforeEncodingTime, 'A command publish failure must preserve old artifact bytes and timestamp.');
    clearstatcache(true, $locationPath);
    ask008aAssert(file_get_contents($locationPath) === $beforeEncodingLocation && filemtime($locationPath) === $beforeEncodingLocationTime, 'Encoding failure must preserve the old location cache.');
    ask008aAssert(ask008aTempFiles($patternPath) === [] && ask008aTempFiles($locationPath) === [], 'Encoding failure must leave no temporary files.');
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
    file_put_contents($patternPath, json_encode(['tables' => [
        'inventory.synthetic__t' => ['sampleValues' => ['payload' => ['ASK008A_UNREADABLE_FIXTURE']]],
    ]]));
    chmod($patternPath, 0000);
    clearstatcache(true, $patternPath);
    if (is_readable($patternPath)) {
        fwrite(STDOUT, "SKIP: unreadable-file loader case; this user can read mode 0000 files.\n");
    } else {
        ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'An unreadable pattern file must load as empty guidance.');
        $assertEmptyPrompt('Unreadable pattern file');
    }
    chmod($patternPath, 0600);
    file_put_contents($patternPath, json_encode(['tables' => 'bad']));
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'Non-array tables must load as empty guidance.');
    $assertEmptyPrompt('Non-array tables');
    file_put_contents($patternPath, json_encode(['tables' => [$poLineTable => 'bad']]));
    ask008aAssert(FolioSchemaService::loadDataPatterns() === [], 'A non-array table entry must load as empty guidance.');
    $assertEmptyPrompt('Non-array table entry');
    $badEntryShow = new Ask008aTestController('data-patterns', $app);
    ask008aAssert($badEntryShow->actionShow() !== ExitCode::OK && strpos($badEntryShow->errors, 'Failed to parse') !== false,
        'show must report a non-array table entry as malformed.');
    $sampleList = array_map(function ($i) { return 'ASK008A_RAW_' . $i; }, range(0, 19));
    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => $sampleList], 'sampleComplete' => ['payment_status' => true]],
    ]]));
    $raw = FolioSchemaService::loadDataPatterns();
    ask008aAssert($raw[$poLineTable]['sampleValues']['payment_status'] === $sampleList && $raw[$poLineTable]['sampleComplete']['payment_status'] === true, 'The raw loader must return the full value list and boolean.');
    $promptComplete = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintComplete = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert(strpos($promptComplete, 'ASK008A_RAW_0') !== false, 'Prompt must include the distinctive displayed sample value.');
    ask008aAssert(strpos($promptComplete, 'sampleComplete') === false, 'Completeness metadata must never appear in prompt text.');

    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => $sampleList], 'sampleComplete' => ['payment_status' => false]],
    ]]));
    $promptTruncated = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintTruncated = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert($promptComplete === $promptTruncated && $fingerprintComplete === $fingerprintTruncated, 'Flipping only sampleComplete must not change prompt text or direct-reuse fingerprint.');

    $changedSampleList = $sampleList;
    $changedSampleList[0] = 'ASK008A_CHANGED_SAMPLE';
    file_put_contents($patternPath, json_encode(['tables' => [
        $poLineTable => ['sampleValues' => ['payment_status' => $changedSampleList], 'sampleComplete' => ['payment_status' => false]],
    ]]));
    $promptChanged = FolioSchemaService::buildSchemaContext('synthetic prompt');
    $fingerprintChanged = QueryMemoryService::currentDirectReuseSchemaFingerprint('synthetic prompt');
    ask008aAssert($promptChanged !== $promptTruncated && $fingerprintChanged !== $fingerprintTruncated, 'Changing a displayed sample value must change both prompt and fingerprint.');
    ask008aAssert(strpos($promptChanged, 'ASK008A_CHANGED_SAMPLE') !== false, 'The positive-control value must be displayed in prompt guidance.');
});

ask008aRemoveTree($root);

if (!empty($failures)) {
    fwrite(STDERR, "DataPatternSamplingServiceTest failed:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "DataPatternSamplingServiceTest passed\n";
