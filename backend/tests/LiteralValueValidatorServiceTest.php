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

function literalRecord(string $table, string $column, string $literal, array $values): array
{
    return ['table' => $table, 'column' => $column, 'literal' => $literal,
        'sampledValues' => array_slice($values, 0, 26), 'sampledCount' => count($values)];
}

function literalPattern(array $values): array
{
    $complete = [];
    foreach ($values as $column => $sample) $complete[$column] = true;
    return ['sampleValues' => $values, 'sampleComplete' => $complete];
}

$service = new LiteralValueValidatorService();
$formats = ['Electronic Resource', 'Other', 'P/E Mix', 'Physical Resource'];
$patterns = [
    'acq.po_line__t' => literalPattern(['order_format' => $formats, 'note' => ['Cancelled by vendor ', "O'Brien"], 'emptyish' => ['', '0']]),
    'acq.other__t' => literalPattern(['order_format' => ['Known']]),
    's.t' => literalPattern(['c' => ['ok'], 'C' => ['other'], 'flag' => ['ok'], 'and' => ['ok'], 'or' => ['ok'], 'case' => ['ok']]),
    's.T' => literalPattern(['c' => ['ok']]),
    's.u' => literalPattern(['id' => ['known']]),
    's.v' => literalPattern(['id' => ['known']]),
    'public.b' => literalPattern(['c' => ['ok']]),
    'other.t' => literalPattern(['c' => ['ok']]),
];
$bad = literalRecord('acq.po_line__t', 'order_format', 'Ongoing', $formats);

$basic = [
    ["SELECT p.order_format FROM acq.po_line__t p WHERE p.order_format = 'Ongoing'", [$bad]],
    ["SELECT p.order_format FROM acq.po_line__t p WHERE p.order_format = 'Electronic Resource'", []],
    ["SELECT p.order_format FROM acq.po_line__t p WHERE p.order_format IN ('Electronic Resource', 'Ongoing')", [$bad]],
    ["SELECT p.order_format FROM acq.po_line__t p WHERE 'Ongoing' = p.order_format", [$bad]],
    ["SELECT p.order_format FROM acq.po_line__t p WHERE p.order_format = 'Ongoing';", [$bad]],
];
foreach ($basic as $case) literalAssertSame($case[1], $service->validate($case[0], $patterns), 'Basic comparison failed: ' . $case[0]);

$many = [];
for ($i = 1; $i <= 27; $i++) $many[] = 'value ' . $i;
$manyMap = ['s.t' => literalPattern(['c' => $many])];
literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE p.c = 'value 27'", $manyMap), 'Membership must use the full sample.');
literalAssertSame([literalRecord('s.t', 'c', 'missing', $many)], $service->validate("SELECT * FROM s.t p WHERE p.c = 'missing'", $manyMap), 'The display excerpt is capped independently of comparison.');
literalAssertSame([literalRecord('s.t', 'c', '', ['0'])], $service->validate("SELECT * FROM s.t p WHERE p.c = ''", ['s.t' => literalPattern(['c' => ['0']])]), 'Empty string must differ from zero string.');

$atomCases = [
    ["SELECT * FROM acq.po_line__t p WHERE p.note = 'Cancelled by vendor'", [literalRecord('acq.po_line__t', 'note', 'Cancelled by vendor', ['Cancelled by vendor ', "O'Brien"])]],
    ["SELECT * FROM acq.po_line__t p WHERE p.note = 'O''Brien'", []],
    ["SELECT * FROM acq.po_line__t p WHERE p.emptyish = '' AND p.emptyish = '0'", []],
    ["SELECT * FROM acq.po_line__t p WHERE p.emptyish = '00'", [literalRecord('acq.po_line__t', 'emptyish', '00', ['', '0'])]],
    ["SELECT * FROM acq.po_line__t p WHERE p.order_format IN ('absent one', 'absent two')", [
        literalRecord('acq.po_line__t', 'order_format', 'absent one', $formats),
        literalRecord('acq.po_line__t', 'order_format', 'absent two', $formats),
    ]],
    ["SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing' AND p.note NOT IN ('x')", [$bad]],
    ["SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing' AND p.note = $1", []],
];
foreach ($atomCases as $case) literalAssertSame($case[1], $service->validate($case[0], $patterns), 'Atom case failed: ' . $case[0]);

$ineligible = [
    ['sampleValues' => ['c' => ['ok']]],
    ['sampleValues' => ['c' => ['ok']], 'sampleComplete' => ['c' => false]],
    ['sampleValues' => ['c' => ['ok']], 'sampleComplete' => ['c' => 1]],
    ['sampleValues' => ['c' => ['ok']], 'sampleComplete' => ['c' => 'true']],
    ['sampleComplete' => ['c' => true]],
    ['sampleValues' => ['c' => []], 'sampleComplete' => ['c' => true]],
    ['sampleValues' => ['c' => 'ok'], 'sampleComplete' => ['c' => true]],
    ['sampleValues' => ['c' => ['ok', 1]], 'sampleComplete' => ['c' => true]],
    ['sampleValues' => ['c' => ['name' => 'ok']], 'sampleComplete' => ['c' => true]],
];
foreach ($ineligible as $entry) literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad'", ['s.t' => $entry]), 'Ineligible sample must be ignored.');
$sibling = ['s.t' => ['sampleValues' => ['c' => ['ok'], 'note' => ['known']], 'sampleComplete' => ['c' => 1, 'note' => true]]];
literalAssertSame([literalRecord('s.t', 'note', 'bad', ['known'])], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad' AND p.note = 'bad'", $sibling), 'A bad column sample must not suppress a valid sibling.');

$unsupported = [
    'TRIM(p.note) = \'x\'', 'LOWER(p.note) = \'x\'', 'UPPER(p.note) = \'x\'', 'p.note::text = \'x\'',
    'p.note ILIKE \'x\'', 'p.note LIKE \'x\'', 'p.note <> \'x\'', 'p.note != \'x\'',
    'p.note NOT IN (\'x\')', 'p.note IN (\'x\', $1)', 'p.note = 1', 'p.note COLLATE c = \'x\'',
    'p.note = LOWER(\'x\')', '\'x\' = p.note::text', 'p.note IN (SELECT c FROM s.u)',
    'p.note BETWEEN \'a\' AND \'x\'', "CASE WHEN p.note = 'x' THEN TRUE ELSE FALSE END",
    "'p.note = ''x''' = 'z'", 'p.unknown = \'x\'', 'other.note = \'x\'', 'note = \'x\'',
];
foreach ($unsupported as $expression) literalAssertSame([], $service->validate('SELECT * FROM acq.po_line__t p WHERE ' . $expression, $patterns), 'Unsupported atom must be skipped: ' . $expression);

$scopeCases = [
    ["SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing' AND (p.note = 'x' OR p.note = 'y')", [$bad]],
    ["SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing' AND p.note = 'x' OR p.note = 'y'", []],
    ["SELECT * FROM acq.po_line__t p JOIN acq.other__t q ON p.order_format = 'Ongoing'", [$bad]],
    ["SELECT * FROM acq.po_line__t p LEFT JOIN acq.other__t q ON p.order_format = 'Ongoing'", [$bad]],
    ["WITH a AS (SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing'), b AS (SELECT * FROM a) SELECT * FROM b", [$bad]],
    ["WITH a AS (SELECT * FROM acq.po_line__t p WHERE p.order_format = 'Ongoing') SELECT * FROM a JOIN acq.other__t p ON a.order_format = p.order_format WHERE p.order_format = 'Different'", [literalRecord('acq.other__t', 'order_format', 'Different', ['Known']), $bad]],
];
foreach ($scopeCases as $case) literalAssertSame($case[1], $service->validate($case[0], $patterns), 'Scope case failed: ' . $case[0]);

$bindingCases = [
    ["SELECT * FROM po_line__t p WHERE p.order_format = 'Ongoing'", [$bad]],
    ["SELECT * FROM acq.po_line__t p JOIN acq.other__t p ON p.order_format = 'Ongoing'", []],
    ["SELECT * FROM s.t p(flag, c) WHERE p.flag = 'bad'", []],
    ["WITH base AS (SELECT * FROM s.t t) SELECT * FROM base p WHERE p.c = 'bad'", []],
];
foreach ($bindingCases as $case) literalAssertSame($case[1], $service->validate($case[0], $patterns), 'Binding case failed: ' . $case[0]);
literalAssertSame([], $service->validate("SELECT * FROM s.t p(flag, c) WHERE p.flag = 'bad'", [
    's.t' => literalPattern(['c' => ['bad'], 'flag' => ['ok']]),
]), 'A column alias list must prevent binding to swapped sample columns.');
literalAssertSame([], $service->validate("WITH base AS (SELECT * FROM s.t t) SELECT * FROM base p WHERE p.c = 'bad'", [
    's.t' => literalPattern(['c' => ['ok']]), 'public.base' => literalPattern(['c' => ['ok']]),
]), 'A CTE source must not resolve to a physical table with the same name.');

$unsupportedCtes = [
    "WITH RECURSIVE x AS (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT * FROM x",
    "WITH x AS MATERIALIZED (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT * FROM x",
    "WITH x AS NOT MATERIALIZED (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT * FROM x",
];
foreach ($unsupportedCtes as $sql) literalAssertSame([], $service->validate($sql, $patterns), 'Unsupported CTE form must skip the statement: ' . $sql);

$reviewMap = $patterns;
$reviewCases = [
    [1, "SELECT p.\"C\" FROM s.t p WHERE p.c = 'ok' AND p.c = 'bad'", []],
    [2, "SELECT * FROM s.t p WHERE p.\"flag AND p.c = 'bad'\" AND p.c = 'bad'", []],
    [3, "SELECT * FROM s.\"T\" p WHERE p.c = 'ok' AND p.c = 'bad'", []],
    [4, "WITH t(c) AS (VALUES ('ok')) SELECT * FROM t p WHERE p.c = 'ok' AND p.c = 'bad'", []],
    [5, "SELECT * FROM s.t p JOIN (SELECT 'ok' AS c) AS p ON TRUE WHERE p.c = 'bad'", []],
    [6, "SELECT * FROM s.t p WHERE TRUE-- AND p.c = 'bad'\n AND p.c = 'bad'", []],
    [7, "SELECT * FROM s.t p JOIN s.u u ON p.c = 'bad' AND left('xy', 1) = 'x' OR TRUE", []],
    [8, "WITH ghost AS (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT * FROM s.u l JOIN s.v r ON l.id IS DISTINCT FROM ghost", []],
    [9, "WITH a AS (SELECT * FROM b), b AS (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT * FROM a", []],
    [10, "SELECT * FROM s.t p WHERE p.c = 'bad' AND p.case IS NULL OR TRUE", []],
    [11, "SELECT * FROM s.t p WHERE ARRAY[TRUE AND p.c = 'bad' AND TRUE] = ARRAY[FALSE] AND p.c = 'bad'", []],
    [12, "SELECT \$é\$a b\$é\$ FROM s.t p WHERE p.c = 'bad'", []],
    [13, "SELECT * FROM s.t p WHERE p.c = 'bad' AND E'abc\\'", []],
    [14, "SELECT * FROM s.t p WHERE p.c = 'bad' ORDER BY \"(\", 1)", []],
    [15, "SELECT * FROM s.t p WHERE p.c IN ('bad',)", []],
    [16, "WITH needed AS (SELECT * FROM s.t p WHERE p.c = 'bad') SELECT 1 WHERE EXISTS (SELECT 1 FROM needed)", [literalRecord('s.t', 'c', 'bad', ['ok'])]],
    [17, "SELECT * FROM s.t p LEFT JOIN (SELECT 1 AS n) d ON p.c = 'bad'", [literalRecord('s.t', 'c', 'bad', ['ok'])]],
    [18, "SELECT * FROM s.t p WHERE CASE WHEN TRUE AND p.c = 'case' AND TRUE THEN TRUE ELSE FALSE END AND TRUE BETWEEN FALSE AND (p.c = 'range') AND NOT (p.c = 'neg')", []],
    [21, "SELECT * FROM t p WHERE p.c = 'bad'", []],
];
$reviewMap['s.t']['sampleValues']['c'] = ['ok'];
$reviewMap['s.t']['sampleComplete']['c'] = true;
$reviewMap['s.T'] = literalPattern(['c' => ['ok']]);
$reviewMap['public.b'] = literalPattern(['c' => ['ok']]);
$reviewMap['other.t'] = literalPattern(['c' => ['ok']]);
foreach ($reviewCases as $case) literalAssertSame($case[2], $service->validate($case[1], $reviewMap), 'Review finding #' . $case[0] . ' regression failed.');

$zeroMap = ['s.t' => literalPattern(['c' => ['0']])];
literalAssertSame([literalRecord('s.t', 'c', '', ['0'])], $service->validate("SELECT * FROM s.t p WHERE p.c = ''", $zeroMap), 'Finding #19: empty string differs from sampled zero.');
$twoMissing = [literalRecord('s.t', 'c', 'x', ['ok']), literalRecord('s.t', 'c', 'y', ['ok'])];
literalAssertSame($twoMissing, $service->validate("SELECT * FROM s.t p WHERE p.c IN ('x','y')", ['s.t' => literalPattern(['c' => ['ok']])]), 'Finding #20: every absent IN member is returned.');
literalAssertSame([], $service->validate("SELECT * FROM t p WHERE p.c = 'bad'", ['s.t' => literalPattern(['c' => ['ok']]), 'other.t' => literalPattern(['c' => ['ok']])]), 'Finding #21: ambiguous unqualified tables are skipped.');

$lexicalCases = [
    ["SELECT p.\"C\" FROM s.t p WHERE p.c = 'ok' AND p.c = 'bad'", []],
    ["SELECT * FROM s.t p WHERE p.\"flag AND p.c = 'bad'\" AND p.c = 'bad'", []],
    ["SELECT * FROM s.\"T\" p WHERE p.c = 'ok' AND p.c = 'bad'", []],
    ["SELECT * FROM s.t p WHERE TRUE-- AND p.c = 'bad'\n AND p.c = 'bad'", []],
    ["SELECT * FROM s.t p WHERE ARRAY[TRUE AND p.c = 'bad' AND TRUE] = ARRAY[FALSE] AND p.c = 'bad'", []],
    ["SELECT \$é\$a b\$é\$ FROM s.t p WHERE p.c = 'bad'", []],
    ["SELECT * FROM s.t p WHERE p.c = 'bad' AND E'abc\\'", []],
    ["SELECT * FROM s.t p WHERE p.c = 'bad' ORDER BY \"(\", 1)", []],
    ["SELECT * FROM s.t p WHERE p.c = 'bad' /* outer /* nested */ */", []],
    ["SELECT * FROM s.t p WHERE p.c = 'bad' AND U&'text' = 'text'", []],
];
foreach ($lexicalCases as $case) literalAssertSame($case[1], $service->validate($case[0], $reviewMap), 'Whole-statement lexical skip failed: ' . $case[0]);

literalAssertSame([], $service->validate('', $patterns), 'Empty SQL must return no records.');
literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad", $reviewMap), 'Unterminated literal must return no records.');
literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE (p.c = 'bad'", $reviewMap), 'Unbalanced punctuation must return no records.');
literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad'", ['s.t' => literalPattern(['c' => ['bad']])]), 'Each call must use its supplied map.');
literalAssertSame([literalRecord('s.t', 'c', 'bad', ['ok'])], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad'", $reviewMap), 'Calls must not retain prior maps.');
literalAssertSame([], $service->validate("SELECT * FROM s.t p WHERE p.c = 'bad'"), 'An omitted map must return no records.');

fwrite(STDOUT, "LiteralValueValidatorService test passed\n");
