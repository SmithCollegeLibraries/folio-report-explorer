<?php

require_once __DIR__ . '/../services/LiteralValueValidatorService.php';

use app\services\LiteralValueValidatorService;

function literalAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$service = new LiteralValueValidatorService();
$values = ['Electronic Resource', 'Other', 'P/E Mix', 'Physical Resource'];
$patterns = [
    'acq.po_line__t' => [
        'sampleValues' => ['order_format' => $values, 'note' => ['Cancelled by vendor ', "O'Brien"], 'emptyish' => ['', '0']],
        'sampleComplete' => ['order_format' => true, 'note' => true, 'emptyish' => true],
    ],
    'acq.other__t' => [
        'sampleValues' => ['order_format' => ['Known']],
        'sampleComplete' => ['order_format' => true],
    ],
];
$record = [
    'table' => 'acq.po_line__t', 'column' => 'order_format', 'literal' => 'Ongoing',
    'sampledValues' => $values, 'sampledCount' => 4,
];
$equalities = [
    ['SELECT pl.order_format FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\'', [$record]],
    ['SELECT pl.order_format FROM acq.po_line__t pl WHERE pl.order_format = \'Electronic Resource\'', []],
    ['SELECT pl.order_format FROM acq.po_line__t pl WHERE pl.order_format IN (\'Electronic Resource\', \'Ongoing\')', [$record]],
    ['SELECT pl.order_format FROM acq.po_line__t pl WHERE \'Ongoing\' = pl.order_format', [$record]],
    ['SELECT pl.order_format FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\';', [$record]],
];
foreach ($equalities as $case) literalAssertSame($case[1], $service->validate($case[0], $patterns), 'Literal equality case failed: ' . $case[0]);

$many = [];
for ($i = 1; $i <= 27; $i++) $many[] = 'value ' . $i;
$manyPatterns = ['acq.po_line__t' => ['sampleValues' => ['order_format' => $many], 'sampleComplete' => ['order_format' => true]]];
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'value 27'", $manyPatterns), 'The full sample must be used for membership.');
literalAssertSame([[
    'table' => 'acq.po_line__t', 'column' => 'order_format', 'literal' => 'missing',
    'sampledValues' => array_slice($many, 0, 26), 'sampledCount' => 27,
]], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'missing'", $manyPatterns), 'The display excerpt must not truncate comparison data.');

$positive = [
    ["SELECT * FROM acq.po_line__t pl WHERE pl.note = 'Cancelled by vendor'", 'note', 'Cancelled by vendor'],
    ["SELECT * FROM acq.po_line__t pl WHERE pl.emptyish = '00'", 'emptyish', 'not-in-record'],
    ["SELECT * FROM acq.po_line__t pl WHERE pl.\"order_format\" = 'Ongoing'", 'order_format', 'Ongoing'],
];
foreach ($positive as $case) {
    $expected = $case[2] === 'not-in-record' ? [[
        'table' => 'acq.po_line__t', 'column' => $case[1], 'literal' => '00',
        'sampledValues' => ['', '0'], 'sampledCount' => 2,
    ]] : [[
        'table' => 'acq.po_line__t', 'column' => $case[1], 'literal' => $case[2],
        'sampledValues' => $patterns['acq.po_line__t']['sampleValues'][$case[1]],
        'sampledCount' => count($patterns['acq.po_line__t']['sampleValues'][$case[1]]),
    ]];
    literalAssertSame($expected, $service->validate($case[0], $patterns), 'Literal decoding or quoted-column case failed: ' . $case[0]);
}
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.note = 'O''Brien'", $patterns), 'Escaped apostrophes must compare against the decoded sample value.');
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.emptyish = '' AND pl.emptyish = '0'", $patterns), 'Empty strings and zero strings must match only themselves.');

$negative = [
    ['flag missing', ['sampleValues' => ['order_format' => $values]]],
    ['flag false', ['sampleValues' => ['order_format' => $values], 'sampleComplete' => ['order_format' => false]]],
    ['flag integer', ['sampleValues' => ['order_format' => $values], 'sampleComplete' => ['order_format' => 1]]],
    ['flag string', ['sampleValues' => ['order_format' => $values], 'sampleComplete' => ['order_format' => 'true']]],
    ['values missing', ['sampleComplete' => ['order_format' => true]]],
    ['values empty', ['sampleValues' => ['order_format' => []], 'sampleComplete' => ['order_format' => true]]],
    ['values scalar', ['sampleValues' => ['order_format' => 'Other'], 'sampleComplete' => ['order_format' => true]]],
    ['values contain non-string', ['sampleValues' => ['order_format' => ['Other', 1]], 'sampleComplete' => ['order_format' => true]]],
    ['values are not a list', ['sampleValues' => ['order_format' => ['first' => 'Other']], 'sampleComplete' => ['order_format' => true]]],
];
foreach ($negative as $case) {
    $map = ['acq.po_line__t' => $case[1]];
    literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing'", $map), 'Ineligible sample must be skipped: ' . $case[0]);
}
$sibling = ['acq.po_line__t' => [
    'sampleValues' => ['order_format' => $values, 'note' => ['known']],
    'sampleComplete' => ['order_format' => 1, 'note' => true],
]];
literalAssertSame([[
    'table' => 'acq.po_line__t', 'column' => 'note', 'literal' => 'missing',
    'sampledValues' => ['known'], 'sampledCount' => 1,
]], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing' AND pl.note = 'missing'", $sibling), 'An ineligible column must not suppress a valid sibling column.');

$unsupported = [
    'TRIM(pl.note) = \'Cancelled by vendor\'', 'LOWER(pl.note) = \'cancelled by vendor\'',
    'UPPER(pl.note) = \'CANCELLED BY VENDOR\'', 'pl.note::text = \'Cancelled by vendor\'',
    'pl.note ILIKE \'Cancelled%\'', 'pl.order_format <> \'Ongoing\'',
    'pl.order_format NOT IN (\'Ongoing\')', 'pl.order_format = $1',
    'pl.order_format IN (\'Ongoing\', $1)', 'pl.order_format = 1',
    'pl.note COLLATE "C" = \'Cancelled by vendor\'',
    'pl.order_format != \'Ongoing\'', 'pl.order_format LIKE \'Ongoing\'',
    'pl.order_format NOT = \'Ongoing\'', 'pl.order_format IN (SELECT order_format FROM acq.other__t)',
    'pl.note = LOWER(\'Cancelled by vendor\')', '\'Cancelled by vendor\' = pl.note::text',
    "'pl.order_format = ''Ongoing''' = 'x'",
    'pl.order_format BETWEEN \'A\' AND \'Ongoing\'',
    "CASE WHEN pl.order_format = 'Ongoing' THEN 1 ELSE 0 END = 1",
    'pl."Order_Format" = \'Ongoing\'',
];
foreach ($unsupported as $expression) {
    literalAssertSame([], $service->validate('SELECT * FROM acq.po_line__t pl WHERE ' . $expression, $patterns), 'Unsupported predicate must be skipped: ' . $expression);
}

$unbound = [
    'SELECT * FROM acq.po_line__t pl WHERE other.order_format = \'Ongoing\'',
    'SELECT * FROM acq.po_line__t pl WHERE order_format = \'Ongoing\'',
    'WITH c AS (SELECT * FROM acq.po_line__t pl) SELECT * FROM c WHERE c.order_format = \'Ongoing\'',
    'SELECT * FROM (SELECT * FROM acq.po_line__t) pl WHERE pl.order_format = \'Ongoing\'',
    'SELECT * FROM acq.po_line__t pl JOIN acq.other__t pl ON pl.order_format = \'Ongoing\'',
    'SELECT * FROM acq.po_line__t AS pl(note, order_format) WHERE pl.order_format = \'Ongoing\'',
    'SELECT * FROM acq.po_line__t pl WHERE pl.unsampled = \'Ongoing\'',
    'WITH unused AS (SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\') SELECT 1',
];
foreach ($unbound as $sql) literalAssertSame([], $service->validate($sql, $patterns), 'Unbound or unreachable source must be skipped: ' . $sql);
literalAssertSame([$record], $service->validate("SELECT * FROM po_line__t pl WHERE pl.order_format = 'Ongoing'", $patterns), 'A unique unqualified table name must resolve to its physical table.');

$guarded = [
    'SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\' AND pl.note NOT IN (\'x\')',
    'SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\' AND pl.note = $1',
    'SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\' AND (pl.note = \'x\' OR pl.note = \'y\')',
    'SELECT * FROM acq.po_line__t pl JOIN acq.other__t ot ON pl.order_format = \'Ongoing\'',
    'SELECT * FROM acq.po_line__t pl LEFT JOIN acq.other__t ot ON pl.order_format = \'Ongoing\'',
    'WITH a AS (SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\'), b AS (SELECT * FROM a) SELECT * FROM b',
    'WITH a AS (SELECT * FROM acq.po_line__t pl WHERE pl.order_format = \'Ongoing\') SELECT * FROM a JOIN acq.other__t pl ON a.order_format = pl.order_format WHERE pl.order_format = \'Different\'',
];
foreach ($guarded as $sql) {
    $expected = [$record];
    if (strpos($sql, 'acq.other__t pl') !== false) {
        $expected = [
            ['table' => 'acq.other__t', 'column' => 'order_format', 'literal' => 'Different', 'sampledValues' => ['Known'], 'sampledCount' => 1],
            $record,
        ];
    }
    literalAssertSame($expected, $service->validate($sql, $patterns), 'Supported predicate must be checked in its own boolean/source scope: ' . $sql);
}
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing' AND pl.note = 'x' OR pl.note = 'y'", $patterns), 'Top-level OR must skip the full expression.');

$badInputs = [
    '', '   ', "SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'unterminated",
    "SELECT * FROM acq.po_line__t pl WHERE (pl.order_format = 'Ongoing'",
    "SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing' /* outer /* nested */ */",
    "SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing' AND \$\$pl.order_format = 'x'\$\$ = 'x'",
    "SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing' AND \$tag\$pl.order_format = 'x'\$tag\$ = 'x'",
    "SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Electronic Resource' -- pl.order_format = 'x'\n",
];
foreach ($badInputs as $sql) literalAssertSame([], $service->validate($sql, $patterns), 'Malformed or lexically unsupported SQL must return no records: ' . $sql);

$flagged = $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing'", $patterns);
literalAssertSame($record, $flagged[0] ?? null, 'A call must use only its supplied pattern map.');
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing'", ['acq.po_line__t' => ['sampleValues' => ['order_format' => ['Ongoing']], 'sampleComplete' => ['order_format' => true]]]), 'A later call must use the newly supplied map.');
literalAssertSame([], $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing'"), 'An omitted map must return no records.');
literalAssertSame($record, $service->validate("SELECT * FROM acq.po_line__t pl WHERE pl.order_format = 'Ongoing'", $patterns)[0] ?? null, 'A later call must not reuse prior state.');

fwrite(STDOUT, "LiteralValueValidatorService test passed\n");
