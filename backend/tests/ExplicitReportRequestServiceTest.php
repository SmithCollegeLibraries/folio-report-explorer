<?php

$servicePath = __DIR__ . '/../services/ExplicitReportRequestService.php';
if (!file_exists($servicePath)) {
    fwrite(STDERR, "ExplicitReportRequestService is missing at {$servicePath}\n");
    exit(1);
}

require_once $servicePath;

use app\services\ExplicitReportRequestService;

function explicitAssertTrue($actual, string $message): void
{
    if ($actual !== true) {
        fwrite(STDERR, $message . "\nExpected: true\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function explicitAssertFalse($actual, string $message): void
{
    if ($actual !== false) {
        fwrite(STDERR, $message . "\nExpected: false\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function explicitAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$request = ExplicitReportRequestService::extract(
    'For instance numbers in0001, in0002, show title, barcode, and publication date. Limit 20.'
);
explicitAssertTrue($request['applicable'], 'Named instance numbers and requested fields should create an explicit request.');
explicitAssertSame(['in0001', 'in0002'], $request['identifiers']['instance_hrid'], 'Comma-separated instance HRIDs must preserve order.');
explicitAssertSame(['title', 'barcode', 'publication_date'], $request['requestedFields'], 'Supported output phrases must be normalized in prompt order.');
explicitAssertSame(20, $request['limit'], 'An explicit limit must be extracted.');
explicitAssertSame(
    "EXPLICIT REPORT VALUES — preserve exactly:\ninstance_hrid: [\"in0001\",\"in0002\"]\nrequested_fields: [\"title\",\"barcode\",\"publication_date\"]\nlimit: 20\nDo not broaden, replace, or infer additional identifiers.",
    ExplicitReportRequestService::buildGuidance($request),
    'Server-authored guidance must preserve the extracted values verbatim.'
);

$newlineRequest = ExplicitReportRequestService::extract("For instance HRIDs:\nin0002\nin0001\nin0002\nshow title.");
explicitAssertSame(['in0002', 'in0001'], $newlineRequest['identifiers']['instance_hrid'], 'Newline-separated duplicate HRIDs must remain first-seen ordered.');

$detachedPrompts = [
    "Using the instance numbers below create a list of titles\nin00000000001\nin00000000002\nin00000000003",
    'Create a list of titles using the following instance numbers: in00000000001, in00000000002, in00000000003',
    'List title and instance number in00000000001 in00000000002 in00000000003',
    'Generate a report from the instance HRIDs listed below in00000000001 in00000000002 in00000000003',
];
foreach ($detachedPrompts as $detachedPrompt) {
    $detachedRequest = ExplicitReportRequestService::extract($detachedPrompt);
    explicitAssertSame(
        ['in00000000001', 'in00000000002', 'in00000000003'],
        $detachedRequest['identifiers']['instance_hrid'] ?? null,
        'Detached instance HRID lists must be extracted for each supported wording.'
    );
}
$L = "\nin00000000001\nin00000000002\nin00000000003";
$staffDetachedPrompts = [
    'Using the instance numbers below create a list of linked barcodes. Include the title.' . $L,
    'Use the instance numbers below to make a list of linked items. Include title and publisher.' . $L,
    'Using the instance numbers below, build a report that includes title, instance number and order status' . $L,
    'Build a report using the instance numbers below that includes barcodes, title, instance number and location' . $L,
    'Using the instance numbers below create a report that includes title, instance number, barcode and location' . $L,
    'Using the instance numbers below, show title under the heading in00000000009 and limit 20' . $L,
    'Using the instance numbers below, create a list of titles, limit 20' . $L,
];
foreach ($staffDetachedPrompts as $staffPrompt) {
    $staffRequest = ExplicitReportRequestService::extract($staffPrompt);
    explicitAssertSame(
        ['in00000000001', 'in00000000002', 'in00000000003'],
        $staffRequest['identifiers']['instance_hrid'] ?? null,
        'Staff detached-list wording must extract only the final HRID block.'
    );
}
$staffWithHeading = ExplicitReportRequestService::extract($staffDetachedPrompts[5]);
explicitAssertSame(['title'], $staffWithHeading['requestedFields'], 'The detached list must not consume an HRID-shaped heading name, and must retain title.');
explicitAssertSame(20, $staffWithHeading['limit'], 'Detached-list parsing must retain the requested limit.');
$staffWithTitles = ExplicitReportRequestService::extract($staffDetachedPrompts[6]);
explicitAssertSame(['title'], $staffWithTitles['requestedFields'], 'Create a list of titles must retain title as a requested field.');
explicitAssertSame(20, $staffWithTitles['limit'], 'A detached list after the output clause must retain its limit.');

foreach ([
    "Using the instance numbers below:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
    "Using instance HRIDs listed below:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
    "Following instance numbers:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
    "Use these instance numbers:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
    "Use instance numbers as follows:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
    "Instance HRIDs:\n" . implode("\n", ['in00000000001', 'in00000000002', 'in00000000003']),
] as $markerPrompt) {
    explicitAssertSame(
        ['in00000000001', 'in00000000002', 'in00000000003'],
        ExplicitReportRequestService::extract($markerPrompt)['identifiers']['instance_hrid'] ?? null,
        'Each supported detached-list marker must use the same final-block grammar.'
    );
}
$familySelectionPrompt = "Using the instance numbers below, generate a list that includes title, publisher and barcode. filter for Smith College Libraries\n\nin00002452774\nin00004512775";
explicitAssertSame(
    ['in00002452774', 'in00004512775'],
    ExplicitReportRequestService::extract($familySelectionPrompt)['identifiers']['instance_hrid'] ?? null,
    'The family-selection detached-list prompt must retain its two explicit HRIDs.'
);
$detachedRequestWithFields = ExplicitReportRequestService::extract(
    "Using the instance numbers below, show title and limit 20\nin00000000001\nin00000000002\nin00000000003"
);
explicitAssertSame(['title'], $detachedRequestWithFields['requestedFields'], 'Detached-list extraction must preserve requested fields.');
explicitAssertSame(20, $detachedRequestWithFields['limit'], 'Detached-list extraction must preserve the requested limit.');

$barcodeRequest = ExplicitReportRequestService::extract('For barcodes "32101012345678", "32101012345679", show title and barcode.');
explicitAssertSame(['32101012345678', '32101012345679'], $barcodeRequest['identifiers']['item_barcode'], 'Quoted barcodes must be extracted only after the barcode anchor.');
$barcodeOnlyHridShaped = ExplicitReportRequestService::extract('For barcode in0001, include the title and instance number');
explicitAssertSame(['in0001'], $barcodeOnlyHridShaped['identifiers']['item_barcode'] ?? null, 'An HRID-shaped barcode must remain an item barcode.');
explicitAssertSame(false, isset($barcodeOnlyHridShaped['identifiers']['instance_hrid']), 'A barcode value must not also be extracted as an instance HRID.');
$outputOnlyLabels = ExplicitReportRequestService::extract('Include the title and instance number');
explicitAssertSame([], $outputOnlyLabels['identifiers'], 'Output-only labels without filter values must not create identifiers.');
$outputOnlyInstanceNumber = ExplicitReportRequestService::extract('Include the instance number in00000000001');
explicitAssertSame([], $outputOnlyInstanceNumber['identifiers'], 'An HRID-shaped word next to an output-only label must not become a filter.');
$outputOnlyInstanceColumn = ExplicitReportRequestService::extract('Include the title and instance number in00000000001');
explicitAssertSame([], $outputOnlyInstanceColumn['identifiers'], 'An output-only instance number column must not capture its HRID-shaped label value.');
$repeatedAnchoredInstances = ExplicitReportRequestService::extract('Show title for instance number in00000000001 and instance number in00000000002');
explicitAssertSame(['in00000000001', 'in00000000002'], $repeatedAnchoredInstances['identifiers']['instance_hrid'] ?? null, 'Repeated anchored instance-number labels must retain base extraction behavior.');
$detachedAndOutputLabel = ExplicitReportRequestService::extract("Using the instance numbers below, include title and instance number\nin00000000001 in00000000002");
explicitAssertSame(['in00000000001', 'in00000000002'], $detachedAndOutputLabel['identifiers']['instance_hrid'] ?? null, 'Output fields between a detached label and its block must not hide the block.');
$sameValueAtDifferentLabels = ExplicitReportRequestService::extract('For barcode in00000000001. For instance number in00000000001.');
explicitAssertSame(['in00000000001'], $sameValueAtDifferentLabels['identifiers']['item_barcode'] ?? null, 'A barcode anchor must retain its value.');
explicitAssertSame(['in00000000001'], $sameValueAtDifferentLabels['identifiers']['instance_hrid'] ?? null, 'The same spelling at a separate instance-number anchor must remain an HRID.');

$uuidRequest = ExplicitReportRequestService::extract('For instance ID 550e8400-e29b-41d4-a716-446655440000 and item ID "550e8400-e29b-41d4-a716-446655440001", show title.');
explicitAssertSame(['550e8400-e29b-41d4-a716-446655440000'], $uuidRequest['identifiers']['instance_id'], 'UUID instance identifiers require an explicit instance ID label.');
explicitAssertSame(['550e8400-e29b-41d4-a716-446655440001'], $uuidRequest['identifiers']['item_id'], 'UUID item identifiers require an explicit item ID label.');

$pluralUuidRequest = ExplicitReportRequestService::extract('For instance IDs 550e8400-e29b-41d4-a716-446655440000 and item IDs 550e8400-e29b-41d4-a716-446655440001, show title.');
explicitAssertSame(['550e8400-e29b-41d4-a716-446655440000'], $pluralUuidRequest['identifiers']['instance_id'], 'Plural instance ID anchors must extract explicit UUIDs.');
explicitAssertSame(['550e8400-e29b-41d4-a716-446655440001'], $pluralUuidRequest['identifiers']['item_id'], 'Plural item ID anchors must extract explicit UUIDs.');

$uppercaseUuid = 'ABCDEFAB-CDEF-CDEF-CDEF-ABCDEFABCDEF';
$uppercaseUuidRequest = ExplicitReportRequestService::extract('For instance ID ' . $uppercaseUuid . ', show title.');
explicitAssertSame([$uppercaseUuid], $uppercaseUuidRequest['identifiers']['instance_id'], 'Explicit UUID spelling and case must be preserved exactly.');

$alphabeticBarcode = ExplicitReportRequestService::extract('For barcode ABCD-EFGH, show title.');
explicitAssertSame(['ABCD-EFGH'], $alphabeticBarcode['identifiers']['item_barcode'], 'Explicitly labelled alphabetic barcodes must be preserved.');
explicitAssertSame(['title'], $alphabeticBarcode['requestedFields'], 'Identifier labels must not become requested output fields.');

$identifierOnlyPrompt = ExplicitReportRequestService::extract('For barcode 32101012345678, show title.');
explicitAssertSame(['title'], $identifierOnlyPrompt['requestedFields'], 'Fields must be extracted only from output-request language.');

$fieldBeforeIdentifier = ExplicitReportRequestService::extract('Show title for barcode ABCD-EFGH.');
explicitAssertSame(['title'], $fieldBeforeIdentifier['requestedFields'], 'Output fields must stop before an identifier filter phrase.');

$filteredByIdentifier = ExplicitReportRequestService::extract('Show title filtered by barcode ABCD-EFGH.');
explicitAssertSame(['title'], $filteredByIdentifier['requestedFields'], 'Output fields must stop before a filtered-by identifier phrase.');

$boundaryValues = array_map(function ($number): string {
    return 'in' . str_pad((string)$number, 5, '0', STR_PAD_LEFT);
}, range(1, 999));
$boundaryValues[] = 'inbc0001';
$boundaryValues[] = $boundaryValues[0];
$boundaryPrompt = 'For instance HRIDs: ' . implode(', ', $boundaryValues)
    . '. For barcode inbc0001. For barcode inbc0001.';
$boundaryRequest = ExplicitReportRequestService::extract($boundaryPrompt);
explicitAssertFalse($boundaryRequest['needsClarification'], 'Exactly 1,000 distinct explicit identifiers across kinds must pass.');
explicitAssertSame(999, count($boundaryRequest['identifiers']['instance_hrid'] ?? []), 'Repeated HRIDs must deduplicate while the mixed identifier total remains at the limit.');
explicitAssertSame(['in00001', 'in00002'], array_slice($boundaryRequest['identifiers']['instance_hrid'], 0, 2), 'Identifier repeats must preserve first-seen order.');
explicitAssertSame(['inbc0001'], $boundaryRequest['identifiers']['item_barcode'] ?? null, 'Repeated barcode values must count once alongside HRIDs.');
$overflowPrompt = $boundaryPrompt . ' For barcode inbc0002.';
$overflowRequest = ExplicitReportRequestService::extract($overflowPrompt);
explicitAssertTrue($overflowRequest['needsClarification'], 'More than 1,000 distinct explicit identifiers must request clarification.');
explicitAssertSame('too_many_explicit_identifiers', $overflowRequest['clarificationReason'], 'Identifier overflow must retain its stable clarification reason.');
explicitAssertSame(1000, count($overflowRequest['identifiers']['instance_hrid'] ?? []) + count($overflowRequest['identifiers']['item_barcode'] ?? []), 'Overflow handling must retain exactly 1,000 distinct values.');
$periodOverflowValues = [];
foreach (range(1, 1001) as $number) {
    $periodOverflowValues[] = sprintf('in%05d', $number);
}
$periodOverflow = ExplicitReportRequestService::extract("Using the instance numbers below.\n" . implode("\n", $periodOverflowValues));
explicitAssertTrue($periodOverflow['needsClarification'], 'A 1,001-value detached block after a period must trigger overflow.');
explicitAssertSame('too_many_explicit_identifiers', $periodOverflow['clarificationReason'], 'Detached-list overflow must retain its stable reason.');
explicitAssertSame(1000, count($periodOverflow['identifiers']['instance_hrid'] ?? []), 'Detached-list overflow must retain exactly 1,000 HRIDs.');

$ordinaryNumbers = ExplicitReportRequestService::extract('Show spending for 2024 with a $20.00 threshold and top 10 results.');
explicitAssertFalse($ordinaryNumbers['applicable'], 'Years, currency, and unlabeled numeric tokens must not become identifiers.');
explicitAssertSame([], $ordinaryNumbers['identifiers'], 'Unlabeled numeric tokens must not produce identifiers.');

$candidate = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.hrid AS instance_hrid, inst.title, item.barcode, inst.publication_date FROM inventory.instance__t inst JOIN inventory.item__t item ON item.id = inst.id WHERE inst.hrid IN ('in0001','in0002') LIMIT 20",
    $request
);
explicitAssertTrue($candidate['valid'], 'A candidate retaining every explicit identifier and supported output should validate.');

$missingIdentifier = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.hrid AS instance_hrid, inst.title, item.barcode, inst.publication_date FROM inventory.instance__t inst JOIN inventory.item__t item ON item.id = inst.id WHERE inst.hrid IN ('in0001') LIMIT 20",
    $request
);
explicitAssertSame(['in0002'], $missingIdentifier['missingIdentifiers'], 'Omitted explicit identifiers must be reported.');
$detachedMissing = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.title FROM inventory.instance__t inst WHERE inst.hrid IN ('in00000000001','in00000000002')",
    ExplicitReportRequestService::extract($detachedPrompts[0])
);
explicitAssertSame(['in00000000003'], $detachedMissing['missingIdentifiers'], 'A detached-list candidate must report its omitted last HRID.');

$broadenedIdentifier = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.hrid AS instance_hrid, inst.title, item.barcode, inst.publication_date FROM inventory.instance__t inst JOIN inventory.item__t item ON item.id = inst.id WHERE inst.hrid IN ('in0001','in0002','in9999') LIMIT 20",
    $request
);
explicitAssertFalse($broadenedIdentifier['valid'], 'An additional identifier on the authoritative filter column must fail exact-set validation.');
explicitAssertSame([], $broadenedIdentifier['missingIdentifiers'], 'A broadened candidate may still contain every requested identifier.');
explicitAssertSame(['in9999'], $broadenedIdentifier['unexpectedIdentifiers'] ?? null, 'Unexpected explicit identifiers must be reported.');

$missingField = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.hrid AS instance_hrid, inst.title, item.barcode FROM inventory.instance__t inst JOIN inventory.item__t item ON item.id = inst.id WHERE inst.hrid IN ('in0001','in0002') LIMIT 20",
    $request
);
explicitAssertSame(['publication_date'], $missingField['missingFields'], 'Omitted supported output fields must be reported.');

$unboundIdentifier = ExplicitReportRequestService::validateCandidate(
    "SELECT 'in0001' AS note, inst.title FROM inventory.instance__t inst WHERE inst.title = 'unrelated' LIMIT 20",
    ExplicitReportRequestService::extract('For instance number in0001, show title. Limit 20.')
);
explicitAssertFalse($unboundIdentifier['valid'], 'An identifier literal outside its supported filter column must not satisfy validation.');
explicitAssertSame(['in0001'], $unboundIdentifier['missingIdentifiers'], 'Identifier validation must require the matching entity filter.');

$lowercaseUuidCandidate = ExplicitReportRequestService::validateCandidate(
    "SELECT inst.title FROM inventory.instance__t inst WHERE inst.id = 'abcdefab-cdef-cdef-cdef-abcdefabcdef'",
    $uppercaseUuidRequest
);
explicitAssertFalse($lowercaseUuidCandidate['valid'], 'A changed UUID case must not satisfy exact-preservation validation.');

foreach ([
    "SELECT inst.title FROM inventory.instance__t inst WHERE inst.hrid <> 'in0001'",
    "SELECT inst.title FROM inventory.instance__t inst WHERE inst.hrid >= 'in0001'",
] as $nonMembershipSql) {
    $nonMembership = ExplicitReportRequestService::validateCandidate(
        $nonMembershipSql,
        ExplicitReportRequestService::extract('For instance number in0001, show title.')
    );
    explicitAssertFalse($nonMembership['valid'], 'Exclusion and range predicates must not satisfy explicit identifier membership.');
}

$cteIdentifier = ExplicitReportRequestService::validateCandidate(
    "WITH filtered AS (SELECT inst.title FROM inventory.instance__t inst WHERE inst.hrid = 'in0001') SELECT filtered.title FROM filtered",
    ExplicitReportRequestService::extract('For instance number in0001, show title.')
);
explicitAssertTrue($cteIdentifier['valid'], 'A positive identifier predicate inside a CTE must satisfy validation.');

$unqualifiedIdentifier = ExplicitReportRequestService::validateCandidate(
    "SELECT title FROM inventory.instance__t WHERE hrid = 'in0001'",
    ExplicitReportRequestService::extract('For instance number in0001, show title.')
);
explicitAssertTrue($unqualifiedIdentifier['valid'], 'An unqualified identifier predicate on one unambiguous relation must satisfy validation.');

$outputListWithTrailingWords = ExplicitReportRequestService::extract(
    'show me all of the vhs and dvds in hillyer library. Include the title, call number, barcode, circulation information'
);
explicitAssertSame(
    [],
    $outputListWithTrailingWords['identifiers'],
    'A barcode named in an output list must not capture the words that follow it as barcode values.'
);
explicitAssertSame(
    ['title', 'barcode'],
    $outputListWithTrailingWords['requestedFields'],
    'A barcode named in an output list remains a requested output field.'
);

$outputListLedByIdentifierLabel = ExplicitReportRequestService::extract(
    'Show me all items in Hillyer. Include the barcode, title, call number'
);
explicitAssertSame(
    [],
    $outputListLedByIdentifierLabel['identifiers'],
    'An output list beginning with an identifier label must not capture the remaining field names as values.'
);

$outputListJoinedByAnd = ExplicitReportRequestService::extract(
    'Include the title, call number, and barcode, circulation information'
);
explicitAssertSame(
    [],
    $outputListJoinedByAnd['identifiers'],
    'A comma-separated output list joined by "and" must not turn its labels into identifier anchors.'
);

$prepositionalBarcodes = ExplicitReportRequestService::extract(
    'Show titles for barcodes 31600001234 and 31600005678.'
);
explicitAssertSame(
    ['31600001234', '31600005678'],
    $prepositionalBarcodes['identifiers']['item_barcode'] ?? null,
    'Barcodes introduced by a filter preposition must still be extracted.'
);

$introducedBarcodes = ExplicitReportRequestService::extract(
    'Include the title. Item barcodes are 31600001234, 31600005678.'
);
explicitAssertSame(
    ['31600001234', '31600005678'],
    $introducedBarcodes['identifiers']['item_barcode'] ?? null,
    'Barcodes introduced by an explicit value marker must still be extracted.'
);

fwrite(STDOUT, "ExplicitReportRequestService test passed\n");
