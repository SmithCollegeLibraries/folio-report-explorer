<?php

defined('YII_ENV') or define('YII_ENV', 'test');
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

require_once __DIR__ . '/../services/FolioSchemaService.php';
require_once __DIR__ . '/../services/LiteralValueWarningService.php';

use app\services\FolioSchemaService;
use app\services\LiteralValueWarningService;

function literalWarningAssert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function literalWarningSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

class LiteralWarningValidatorRecorder
{
    public $calls = [];
    public $records = [];

    public function validate(string $sql, array $tables = []): array
    {
        $this->calls[] = [$sql, $tables];
        return $this->records;
    }
}

$root = sys_get_temp_dir() . '/ask008b2a-patterns-' . uniqid('', true);
mkdir($root . '/data', 0700, true);
Yii::setAlias('@app', $root);
$tables = [
    'orders.po_line__t' => [
        'sampleValues' => ['order_format' => ['Print', 'Online', 'Audio', 'Microform']],
        'sampleComplete' => ['order_format' => true],
    ],
];
$artifact = $root . '/data/data_patterns.json';
file_put_contents($artifact, json_encode(['tables' => $tables], JSON_UNESCAPED_UNICODE));
$service = new LiteralValueWarningService();
$sql = "SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'Ongoing'";
$expected = "These results may be wrong. The filter includes 'Ongoing' for order format, but the latest complete sample of order format contained only: 'Print', 'Online', 'Audio', 'Microform'. 'Ongoing' may belong to a different field. Try rewording your question (for example, name the field you mean), or mark these results as not accurate.";
literalWarningSame([$expected], $service->warningsFor($sql, FolioSchemaService::loadDataPatterns()), 'The real pattern loader should produce the exact actionable warning.');
literalWarningSame([], $service->warningsFor("SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'Print'", FolioSchemaService::loadDataPatterns()), 'A present value must not warn.');
$appendResult = [
    'sql' => $sql, 'dataSource' => 'folio', 'mode' => 'exploratory',
    'route' => 'exploratory_legacy_freeform', 'generationProvenance' => 'ai_built',
];
$appendEvidence = ['generatedSql' => $sql, 'confidenceEvidence' => []];
$service->appendAskWarnings($appendResult, $appendEvidence, true, false);
literalWarningSame([$expected], $appendResult['warnings'] ?? null, 'The default service loader must append the exact artifact warning.');
literalWarningSame(['count' => 1], $appendEvidence['confidenceEvidence']['literalValueWarning'] ?? null, 'The default service must add the warning count marker.');

$warnings = $service->warningsFor(
    "SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format IN ('Missing One', 'Print', 'Missing Two')",
    FolioSchemaService::loadDataPatterns()
);
literalWarningSame(2, count($warnings), 'Each absent member of an IN list must warn once.');
literalWarningAssert(strpos($warnings[0], "'Missing One'") !== false && strpos($warnings[1], "'Missing Two'") !== false, 'Both absent IN members must be named.');

$tables['orders.po_line__t']['sampleValues']['order_format'] = array_map(function ($index) { return 'Sample ' . $index; }, range(1, 30));
file_put_contents($artifact, json_encode(['tables' => $tables]));
$longListWarning = $service->warningsFor($sql, FolioSchemaService::loadDataPatterns())[0];
literalWarningAssert(strpos($longListWarning, "'Sample 26', and 4 more.") !== false, 'Samples beyond the first 26 must be summarized.');

$tables['orders.po_line__t']['sampleValues']['order_format'] = ['Print'];
file_put_contents($artifact, json_encode(['tables' => $tables]));
$displayCases = [
    ["SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = ''", "includes '' for order format"],
    ["SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'x '", "includes 'x ' for order format"],
    ["SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'O''Reilly'", "includes 'O'Reilly' for order format"],
    ["SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'bad\x01value'", "includes 'bad\u{FFFD}value' for order format"],
];
foreach ($displayCases as $case) {
    $warning = $service->warningsFor($case[0], FolioSchemaService::loadDataPatterns())[0] ?? '';
    literalWarningAssert(strpos($warning, $case[1]) !== false, 'Special literal display was not preserved: ' . $case[1]);
    literalWarningAssert(json_encode($warning) !== false, 'Warning output must remain JSON encodable.');
}

$literalAtBoundary = str_repeat('l', 79) . 'é' . 'x';
$sampleAtBoundary = str_repeat('s', 79) . '界' . 'z';
$recorder = new LiteralWarningValidatorRecorder();
$recorder->records = [[
    'column' => 'order_format', 'literal' => $literalAtBoundary,
    'sampledValues' => [$sampleAtBoundary], 'sampledCount' => 1,
]];
$boundaryService = new LiteralValueWarningService($recorder, function () use ($tables) { return $tables; });
$boundaryWarnings = $boundaryService->warningsFor('SELECT 1', $tables);
$quotedBoundary = "'" . mb_substr($literalAtBoundary, 0, 80, 'UTF-8') . '…' . "'";
$sampleBoundary = "'" . mb_substr($sampleAtBoundary, 0, 80, 'UTF-8') . '…' . "'";
literalWarningAssert(strpos($boundaryWarnings[0], $quotedBoundary) !== false, 'Literal truncation must count multibyte characters.');
literalWarningAssert(strpos($boundaryWarnings[0], $sampleBoundary) !== false, 'Sample truncation must count multibyte characters.');
literalWarningAssert(json_encode($boundaryWarnings) !== false, 'Truncated multibyte warning output must encode as JSON.');
literalWarningSame(1, count($recorder->calls), 'warningsFor must call the validator once.');

$apostropheBoundary = str_repeat('a', 79) . "'" . 'tail';
$apostropheRecorder = new LiteralWarningValidatorRecorder();
$apostropheRecorder->records = [[
    'column' => 'order_format', 'literal' => $apostropheBoundary,
    'sampledValues' => ['Print'], 'sampledCount' => 1,
]];
$apostropheWarning = (new LiteralValueWarningService($apostropheRecorder))->warningsFor('SELECT 1', $tables)[0];
$apostropheDisplay = "'" . str_repeat('a', 79) . "'" . '…' . "'";
literalWarningAssert(strpos($apostropheWarning, "includes {$apostropheDisplay} for") !== false, 'An apostrophe at the 80-character boundary must not be escaped or omitted.');

$duplicateRecorder = new LiteralWarningValidatorRecorder();
$duplicateRecorder->records = [
    ['column' => 'order_format', 'literal' => str_repeat('x', 80) . 'a', 'sampledValues' => ['Print'], 'sampledCount' => 1],
    ['column' => 'order_format', 'literal' => str_repeat('x', 80) . 'b', 'sampledValues' => ['Print'], 'sampledCount' => 1],
];
$duplicateWarnings = (new LiteralValueWarningService($duplicateRecorder))->warningsFor('SELECT 1', $tables);
literalWarningSame(2, count($duplicateWarnings), 'Distinct validator records must not be deduplicated when truncation makes their text identical.');
literalWarningSame($duplicateWarnings[0], $duplicateWarnings[1], 'The test values should render identically after truncation.');

$eligible = [
    'sql' => $sql, 'dataSource' => 'folio', 'mode' => 'exploratory',
    'route' => 'exploratory_legacy_freeform', 'generationProvenance' => 'ai_built',
];
$validRecord = ['column' => 'order_format', 'literal' => 'Ongoing', 'sampledValues' => ['Print'], 'sampledCount' => 1];
$unformattableRecords = [
    ['column' => 'order_format', 'sampledValues' => ['Print'], 'sampledCount' => 1],
    ['column' => 'order_format', 'literal' => 7, 'sampledValues' => ['Print'], 'sampledCount' => 1],
    ['column' => 'order_format', 'literal' => 'Ongoing', 'sampledValues' => ['Print', 7], 'sampledCount' => 2],
];
foreach ($unformattableRecords as $unformattable) {
    $invalidRecordValidator = new LiteralWarningValidatorRecorder();
    $invalidRecordValidator->records = [$validRecord, $unformattable];
    $invalidResult = $eligible;
    $invalidResult['warnings'] = ['Existing warning.'];
    $invalidEvidence = ['generatedSql' => $sql, 'confidenceEvidence' => []];
    (new LiteralValueWarningService($invalidRecordValidator, function () use ($tables) { return $tables; }))
        ->appendAskWarnings($invalidResult, $invalidEvidence, true, false);
    literalWarningSame(['Existing warning.'], $invalidResult['warnings'], 'An unformattable validator record must suppress the whole warning batch.');
    literalWarningAssert(!isset($invalidEvidence['confidenceEvidence']['literalValueWarning']), 'An unformattable record must not set a warning marker.');
}

$invalidRecorder = new LiteralWarningValidatorRecorder();
foreach ([[], ['orders.po_line__t' => 'bad']] as $invalidMap) {
    literalWarningSame([], (new LiteralValueWarningService($invalidRecorder))->warningsFor($sql, $invalidMap), 'Empty and malformed table maps must not warn.');
}
literalWarningSame(2, count($invalidRecorder->calls), 'Empty and malformed array maps are delegated to the validator.');
literalWarningSame([[], ['orders.po_line__t' => 'bad']], array_column($invalidRecorder->calls, 1), 'The warning service must pass table maps through without scanning them.');

$loaderRecorder = new LiteralWarningValidatorRecorder();
$loaders = [
    ['stdClass', 'missingLoader'],
    function () { return []; },
    function () { return ['orders.po_line__t' => 'bad']; },
    function () { return 'not a table map'; },
    function () { throw new RuntimeException('synthetic loader failure'); },
];
foreach ($loaders as $loader) {
    $result = $eligible;
    $evidence = ['confidenceEvidence' => []];
    $evidence['generatedSql'] = $sql;
    (new LiteralValueWarningService($loaderRecorder, $loader))->appendAskWarnings($result, $evidence, true, false);
    literalWarningSame([], $result['warnings'] ?? [], 'Missing, empty, malformed, and throwing loaders must fail closed.');
}
literalWarningSame(2, count($loaderRecorder->calls), 'Only the empty and malformed array maps should reach the validator.');

unlink($artifact);
rmdir($root . '/data');
rmdir($root);
echo "Literal value warning service test passed\n";
