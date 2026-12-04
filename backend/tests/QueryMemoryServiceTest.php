<?php

$servicePath = __DIR__ . '/../services/QueryMemoryService.php';
if (!file_exists($servicePath)) {
    fwrite(STDERR, "QueryMemoryService is missing at {$servicePath}\n");
    exit(1);
}

require_once __DIR__ . '/../services/SqlBuilderService.php';
require_once $servicePath;

use app\services\QueryMemoryService;

function assertQueryMemory($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function memoryCandidate(array $overrides = []): array
{
    return array_merge([
        'id' => 'candidate-1',
        'generationId' => 'generation-1',
        'jobId' => 'job-1',
        'question' => 'Show annual circulation at Neilson Library',
        'sql' => 'SELECT COUNT(*) FROM circulation.audit_loan__t',
        'sqlHash' => hash('sha256', 'safe-sql'),
        'dataSource' => 'folio',
        'userId' => 17,
        'generationProvenance' => 'ai_built',
        'resultAccuracy' => 'accurate',
        'accurateFeedbackUserIds' => [17],
        'adminReuseApprovedAt' => null,
        'directReuseSchemaFingerprint' => 'strict-schema-v1',
        'schemaVersionFingerprint' => 'global-schema-v1',
        'scopeFingerprint' => 'scope-smith',
        'reuseSuppressed' => false,
        'savedCount' => 0,
        'downloadedCount' => 0,
        'rerunCount' => 0,
        'followUpCount' => 0,
        'completedAt' => '2026-08-20 10:00:00',
    ], $overrides);
}

$metadataA = ['contextHash' => 'prompt-a', 'version' => '2026-08-27', 'extra' => 'ignored'];
$metadataAReordered = ['version' => '2026-08-27', 'contextHash' => 'prompt-a'];
assertQueryMemory(
    QueryMemoryService::directReuseSchemaFingerprint($metadataA)
        === QueryMemoryService::directReuseSchemaFingerprint($metadataAReordered),
    'Strict schema fingerprints must be stable across metadata key order and ignore unrelated metadata.'
);
assertQueryMemory(
    QueryMemoryService::directReuseSchemaFingerprint($metadataA)
        !== QueryMemoryService::directReuseSchemaFingerprint(['version' => '2026-08-27', 'contextHash' => 'prompt-b']),
    'Strict schema fingerprints must include the prompt-scoped context hash.'
);
assertQueryMemory(
    QueryMemoryService::schemaVersionFingerprint($metadataA)
        === QueryMemoryService::schemaVersionFingerprint(['version' => '2026-08-27', 'contextHash' => 'another-prompt']),
    'Global schema fingerprints must not include the prompt-scoped context hash.'
);
assertQueryMemory(
    QueryMemoryService::scopeFingerprint('FOLIO', ['campuses' => ['Smith', 'Hampshire'], 'domain' => 'Inventory'])
        === QueryMemoryService::scopeFingerprint('folio', ['domain' => 'Inventory', 'campuses' => ['Hampshire', 'Smith']]),
    'Scope fingerprints must canonicalize source, associative keys, and set-like authorized values.'
);

$directRequest = [
    'question' => 'Please show annual circulation at Neilson Library.',
    'dataSource' => 'folio',
    'userId' => 17,
    'directReuseSchemaFingerprint' => 'strict-schema-v1',
    'scopeFingerprint' => 'scope-smith',
];

$trustCases = [
    ['verified_pattern', null, false, 17, 22, true, 'verified_global'],
    ['ai_built', 'accurate', false, 17, 17, true, 'same_user_accurate'],
    ['ai_built', 'accurate', false, 17, 22, false, null],
    ['ai_built', 'accurate', true, 17, 22, true, 'administrator_approved'],
    ['ai_built', 'inaccurate', true, 17, 17, false, null],
    ['ai_built', 'unsure', false, 17, 17, false, null],
    ['ai_built', null, false, 17, 17, false, null],
    [null, 'accurate', false, 17, 17, false, null],
];

foreach ($trustCases as $index => $case) {
    [$provenance, $accuracy, $approved, $candidateUser, $requestUser, $eligible, $trust] = $case;
    $request = array_merge($directRequest, ['userId' => $requestUser]);
    $candidate = memoryCandidate([
        'generationProvenance' => $provenance,
        'resultAccuracy' => $accuracy,
        'adminReuseApprovedAt' => $approved ? '2026-08-26 12:00:00' : null,
        'userId' => $candidateUser,
        'accurateFeedbackUserIds' => $accuracy === 'accurate' ? [$candidateUser] : [],
    ]);
    $match = QueryMemoryService::findDirectReuse($request, [$candidate]);
    assertQueryMemory(($match !== null) === $eligible, "Direct reuse trust case {$index} eligibility was incorrect.");
    assertQueryMemory(($match['reuseTrust'] ?? null) === $trust, "Direct reuse trust case {$index} returned the wrong trust source.");
    if ($match !== null) {
        assertQueryMemory(($match['generationProvenance'] ?? null) === $provenance, 'Direct reuse must preserve immutable provenance.');
    }
}

foreach ([
    ['directReuseSchemaFingerprint' => 'strict-schema-v2'],
    ['scopeFingerprint' => 'scope-hampshire'],
    ['dataSource' => 'local'],
    ['reuseSuppressed' => true],
    ['question' => 'Show acquisition spending by vendor'],
    ['sql' => 'DELETE FROM circulation.audit_loan__t'],
    ['sql' => 'SELECT * FROM users.users__t'],
] as $rejection) {
    assertQueryMemory(
        QueryMemoryService::findDirectReuse($directRequest, [memoryCandidate($rejection)]) === null,
        'Stale, incompatible, suppressed, unsafe, or nonmatching direct candidates must be rejected.'
    );
}

$exampleRequest = [
    'question' => 'Compare circulation trends at Neilson',
    'dataSource' => 'folio',
    'userId' => 17,
    'schemaVersionFingerprint' => 'global-schema-v1',
    'scopeFingerprint' => 'scope-smith',
];
$examples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate([
        'id' => 'neutral',
        'question' => 'Compare yearly borrowing patterns',
        'generationProvenance' => 'ai_built',
        'resultAccuracy' => null,
        'userId' => 31,
        'savedCount' => 9,
        'directReuseSchemaFingerprint' => 'different-prompt-context-a',
    ]),
    memoryCandidate([
        'id' => 'other-accurate',
        'question' => 'Analyze annual loans',
        'generationProvenance' => 'ai_built',
        'resultAccuracy' => 'accurate',
        'userId' => 31,
        'accurateFeedbackUserIds' => [31],
        'directReuseSchemaFingerprint' => 'different-prompt-context-b',
    ]),
    memoryCandidate([
        'id' => 'same-user',
        'question' => 'Show circulation by year',
        'generationProvenance' => 'ai_built',
        'resultAccuracy' => 'accurate',
        'userId' => 17,
        'accurateFeedbackUserIds' => [17],
        'directReuseSchemaFingerprint' => 'different-prompt-context-c',
    ]),
    memoryCandidate([
        'id' => 'admin',
        'question' => 'Circulation summary by library',
        'generationProvenance' => 'ai_built',
        'resultAccuracy' => 'accurate',
        'userId' => 31,
        'accurateFeedbackUserIds' => [31],
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'directReuseSchemaFingerprint' => 'different-prompt-context-d',
    ]),
    memoryCandidate([
        'id' => 'verified',
        'question' => 'Inventory circulation totals',
        'generationProvenance' => 'verified_pattern',
        'resultAccuracy' => null,
        'userId' => 31,
        'directReuseSchemaFingerprint' => 'different-prompt-context-e',
    ]),
], 5);

assertQueryMemory(
    array_column($examples, 'id') === ['verified', 'admin', 'same-user', 'other-accurate', 'neutral'],
    'AI examples must rank by explicit trust tier before similarity and weak signals.'
);
assertQueryMemory(
    array_column($examples, 'rankTier') === [
        'verified_pattern',
        'administrator_approved',
        'same_user_accurate',
        'other_user_accurate',
        'neutral_success',
    ],
    'AI examples must expose stable ranking tiers.'
);

$tieBreakExamples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate(['id' => 'near-high-signals', 'question' => 'Compare circulation', 'resultAccuracy' => null, 'userId' => 31, 'savedCount' => 99]),
    memoryCandidate(['id' => 'exact-low-signals', 'question' => $exampleRequest['question'], 'resultAccuracy' => null, 'userId' => 31, 'completedAt' => '2026-08-18 10:00:00']),
    memoryCandidate(['id' => 'exact-older-signals', 'question' => $exampleRequest['question'], 'resultAccuracy' => null, 'userId' => 31, 'savedCount' => 10, 'completedAt' => '2026-08-19 10:00:00']),
    memoryCandidate(['id' => 'zzz-stable', 'question' => $exampleRequest['question'], 'resultAccuracy' => null, 'userId' => 31, 'savedCount' => 10, 'completedAt' => '2026-08-21 10:00:00']),
    memoryCandidate(['id' => 'aaa-stable', 'question' => $exampleRequest['question'], 'resultAccuracy' => null, 'userId' => 31, 'savedCount' => 10, 'completedAt' => '2026-08-21 10:00:00']),
], 5);
assertQueryMemory(
    array_column($tieBreakExamples, 'id') === [
        'aaa-stable',
        'zzz-stable',
        'exact-older-signals',
        'exact-low-signals',
        'near-high-signals',
    ],
    'Within a tier, ranking must use similarity, weak signals, recency, then stable ID.'
);

$excludedExamples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate(['id' => 'stale', 'schemaVersionFingerprint' => 'global-schema-v2']),
    memoryCandidate(['id' => 'suppressed', 'reuseSuppressed' => true]),
    memoryCandidate(['id' => 'inaccurate', 'resultAccuracy' => 'inaccurate']),
    memoryCandidate(['id' => 'wrong-scope', 'scopeFingerprint' => 'scope-hampshire']),
    memoryCandidate(['id' => 'wrong-source', 'dataSource' => 'local']),
    memoryCandidate(['id' => 'unsafe', 'sql' => 'UPDATE inventory.instance__t SET title = NULL']),
    memoryCandidate(['id' => 'blocked-table', 'sql' => 'SELECT * FROM users.users__t']),
    memoryCandidate(['id' => 'retired-table', 'sql' => 'SELECT category FROM acrl_statistics']),
    memoryCandidate(['id' => 'renamed-retired-table', 'sql' => 'SELECT category FROM acrl_statistics_retired']),
    memoryCandidate([
        'id' => 'retired-name-in-question',
        'question' => 'Show acrl_statistics by year',
    ]),
]);
assertQueryMemory($excludedExamples === [], 'Stale, suppressed, inaccurate, unauthorized, unsafe, and both retired-table examples must be absent.');

$weakOnlyCandidate = memoryCandidate([
    'id' => 'weak-only',
    'resultAccuracy' => null,
    'savedCount' => 100,
    'downloadedCount' => 100,
    'rerunCount' => 100,
    'followUpCount' => 100,
]);
assertQueryMemory(
    QueryMemoryService::findDirectReuse($directRequest, [$weakOnlyCandidate]) === null,
    'Even very high weak-interaction counters must never enable direct AI-built reuse.'
);
$weakExamples = QueryMemoryService::selectAiExamples($exampleRequest, [$weakOnlyCandidate]);
assertQueryMemory(
    ($weakExamples[0]['rankTier'] ?? null) === 'neutral_success',
    'Weak interactions may rank an otherwise compatible AI-built result only in the neutral example tier.'
);

$warnedExamples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate(['id' => 'warned-unrated', 'resultAccuracy' => null, 'literalValueWarning' => true]),
    memoryCandidate(['id' => 'warned-unsure', 'resultAccuracy' => 'unsure', 'literalValueWarning' => true]),
    memoryCandidate(['id' => 'unwarned-sibling', 'resultAccuracy' => null]),
]);
assertQueryMemory(
    array_column($warnedExamples, 'id') === ['unwarned-sibling']
        && ($warnedExamples[0]['rankTier'] ?? null) === 'neutral_success',
    'Warned unrated and unsure generations must be excluded while an unwarned sibling remains a neutral example.'
);

$warnedDirect = memoryCandidate([
    'id' => 'warned-direct',
    'resultAccuracy' => 'accurate',
    'accurateFeedbackUserIds' => [17],
    'literalValueWarning' => true,
    'completedAt' => '2026-08-22 10:00:00',
]);
$unwarnedDirect = memoryCandidate([
    'id' => 'unwarned-direct',
    'resultAccuracy' => 'accurate',
    'completedAt' => '2026-08-20 10:00:00',
]);
$warnedDirectMatch = QueryMemoryService::findDirectReuse($directRequest, [$warnedDirect, $unwarnedDirect]);
assertQueryMemory(
    ($warnedDirectMatch['id'] ?? null) === 'unwarned-direct',
    'Same-user accurate feedback must not directly reuse a warned generation when an unwarned sibling is eligible.'
);

$warnedApprovalExamples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate([
        'id' => 'warned-admin-approved',
        'resultAccuracy' => 'accurate',
        'accurateFeedbackUserIds' => [22],
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'literalValueWarning' => true,
    ]),
    memoryCandidate([
        'id' => 'warned-unsure-timestamp',
        'resultAccuracy' => 'unsure',
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'literalValueWarning' => true,
    ]),
    memoryCandidate([
        'id' => 'warned-unrated-timestamp',
        'resultAccuracy' => null,
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'literalValueWarning' => true,
    ]),
    memoryCandidate([
        'id' => 'warned-other-user-accurate',
        'resultAccuracy' => 'accurate',
        'userId' => 22,
        'accurateFeedbackUserIds' => [22],
        'literalValueWarning' => true,
    ]),
]);
assertQueryMemory(
    array_column($warnedApprovalExamples, 'id') === ['warned-admin-approved']
        && ($warnedApprovalExamples[0]['rankTier'] ?? null) === 'administrator_approved',
    'Only accurate feedback with administrator approval may override a literal-value warning for examples.'
);
$warnedApprovedDirect = QueryMemoryService::findDirectReuse($directRequest, [memoryCandidate([
    'id' => 'warned-admin-approved-direct',
    'resultAccuracy' => 'accurate',
    'userId' => 22,
    'accurateFeedbackUserIds' => [22],
    'adminReuseApprovedAt' => '2026-08-26 12:00:00',
    'literalValueWarning' => true,
])]);
assertQueryMemory(
    ($warnedApprovedDirect['reuseTrust'] ?? null) === 'administrator_approved',
    'Accurate administrator approval may override a literal-value warning for direct reuse.'
);
foreach ([
    ['resultAccuracy' => 'unsure', 'adminReuseApprovedAt' => '2026-08-26 12:00:00'],
    ['resultAccuracy' => null, 'adminReuseApprovedAt' => '2026-08-26 12:00:00'],
    ['resultAccuracy' => 'accurate', 'userId' => 22, 'accurateFeedbackUserIds' => [22]],
] as $warningTrustCase) {
    assertQueryMemory(
        QueryMemoryService::findDirectReuse($directRequest, [memoryCandidate(array_merge(
            ['literalValueWarning' => true],
            $warningTrustCase
        ))]) === null,
        'A warned generation without accurate administrator approval must not be directly reused.'
    );
}

$limitedExamples = QueryMemoryService::selectAiExamples($exampleRequest, [
    memoryCandidate(['id' => 'one', 'generationProvenance' => 'verified_pattern', 'question' => str_repeat('a', 80)]),
    memoryCandidate(['id' => 'two', 'generationProvenance' => 'verified_pattern', 'question' => str_repeat('b', 80)]),
    memoryCandidate(['id' => 'three', 'generationProvenance' => 'verified_pattern', 'question' => str_repeat('c', 80)]),
    memoryCandidate(['id' => 'four', 'generationProvenance' => 'verified_pattern', 'question' => str_repeat('d', 80)]),
], 3, 900);
assertQueryMemory(count($limitedExamples) <= 3, 'AI example count must respect the configured limit.');
assertQueryMemory(
    strlen((string)json_encode($limitedExamples, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) <= 900,
    'AI example payload must respect the configured UTF-8 byte limit.'
);

echo "QueryMemoryServiceTest passed\n";
