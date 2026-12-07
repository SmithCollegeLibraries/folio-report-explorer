<?php

require_once __DIR__ . '/../services/SqlBuilderService.php';
require_once __DIR__ . '/../services/QueryMemoryService.php';

use app\services\QueryMemoryService;

function telemetryAssert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$secretQuestion = 'RAW PROMPT MUST NEVER APPEAR';
$secretSql = 'SELECT secret_raw_sql FROM circulation.audit_loan__t';
$secretNote = 'RAW FEEDBACK NOTE MUST NEVER APPEAR';
$baseRequest = [
    'question' => $secretQuestion,
    'dataSource' => 'folio',
    'userId' => 17,
    'directReuseSchemaFingerprint' => 'strict-current',
    'schemaVersionFingerprint' => 'global-current',
    'scopeFingerprint' => 'scope-current',
];
$baseCandidate = [
    'id' => 'candidate-1',
    'generationId' => 'generation-1',
    'jobId' => 'job-1',
    'question' => $secretQuestion,
    'sql' => $secretSql,
    'sqlHash' => hash('sha256', $secretSql),
    'dataSource' => 'folio',
    'userId' => 17,
    'generationProvenance' => 'ai_built',
    'resultAccuracy' => 'accurate',
    'accurateFeedbackUserIds' => [17],
    'directReuseSchemaFingerprint' => 'strict-current',
    'schemaVersionFingerprint' => 'global-current',
    'scopeFingerprint' => 'scope-current',
    'status' => 'completed',
];

$events = [];
QueryMemoryService::setTelemetrySink(static function (array $event) use (&$events): void {
    $events[] = $event;
});
try {
    QueryMemoryService::findDirectReuse($baseRequest, [$baseCandidate]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, ['reuseSuppressed' => true])]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, ['directReuseSchemaFingerprint' => 'strict-stale'])]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, ['sql' => 'DELETE FROM circulation.audit_loan__t'])]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, [
        'id' => 'warned-direct',
        'literalValueWarning' => true,
        'literalValue' => 'RAW_LITERAL_MUST_NEVER_APPEAR',
    ])]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, [
        'id' => 'warned-suppressed',
        'literalValueWarning' => true,
        'reuseSuppressed' => true,
    ])]);
    QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, [
        'id' => 'warned-approved-unsafe',
        'literalValueWarning' => true,
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'sql' => 'DELETE FROM circulation.audit_loan__t',
    ])]);
    $wrongScopeMatch = QueryMemoryService::findDirectReuse($baseRequest, [array_merge($baseCandidate, [
        'id' => 'warned-approved-wrong-scope',
        'literalValueWarning' => true,
        'adminReuseApprovedAt' => '2026-08-26 12:00:00',
        'scopeFingerprint' => 'scope-other',
    ])]);
    QueryMemoryService::selectAiExamples($baseRequest, [
        $baseCandidate,
        array_merge($baseCandidate, ['id' => 'example-stale', 'schemaVersionFingerprint' => 'global-stale']),
        array_merge($baseCandidate, ['id' => 'example-suppressed', 'reuseSuppressed' => true]),
        array_merge($baseCandidate, [
            'id' => 'warned-example-unrated',
            'resultAccuracy' => null,
            'literalValueWarning' => true,
            'literalValue' => 'RAW_LITERAL_MUST_NEVER_APPEAR',
        ]),
        array_merge($baseCandidate, [
            'id' => 'warned-example-unsure',
            'resultAccuracy' => 'unsure',
            'literalValueWarning' => true,
            'literalValue' => 'RAW_LITERAL_MUST_NEVER_APPEAR',
        ]),
    ]);
    QueryMemoryService::recordCandidateRejected($baseCandidate, 'preflight_failed', 'preflight');
    QueryMemoryService::recordFeedback([
        'feedbackId' => 9,
        'generationId' => 'generation-1',
        'queryJobId' => 'job-1',
        'sqlHash' => hash('sha256', $secretSql),
        'resultAccuracy' => 'inaccurate',
        'schemaVersionFingerprint' => 'global-current',
        'scopeFingerprint' => 'scope-current',
        'feedbackNote' => $secretNote,
    ]);
    QueryMemoryService::recordWeakSignal('generation-1', 'job-1', 'saved', 2);
    QueryMemoryService::recordApprovalChanged(9, 'generation-1', 'job-1', hash('sha256', $secretSql), true, 1);
} finally {
    QueryMemoryService::setTelemetrySink(null);
}

$eventNames = array_column($events, 'event');
foreach ([
    'reuse_selected',
    'reuse_suppressed',
    'reuse_stale',
    'reuse_candidate_rejected',
    'example_selected',
    'feedback_recorded',
    'weak_signal_recorded',
    'reuse_approval_changed',
] as $requiredEvent) {
    telemetryAssert(in_array($requiredEvent, $eventNames, true), "Missing structured telemetry event {$requiredEvent}.");
}

$encoded = json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
telemetryAssert(strpos((string)$encoded, $secretQuestion) === false, 'Telemetry must not contain raw prompts.');
telemetryAssert(strpos((string)$encoded, $secretSql) === false, 'Telemetry must not contain raw SQL.');
telemetryAssert(strpos((string)$encoded, $secretNote) === false, 'Telemetry must not contain feedback notes.');

$allowedKeys = [
    'event', 'candidateId', 'generationId', 'jobId', 'feedbackId', 'sqlHash',
    'reuseTrust', 'tier', 'reason', 'stage', 'count', 'signal', 'approved',
    'administratorId', 'directReuseSchemaFingerprint', 'schemaVersionFingerprint',
    'scopeFingerprint', 'resultAccuracy', 'clearedCount',
];
foreach ($events as $event) {
    telemetryAssert(array_diff(array_keys($event), $allowedKeys) === [], 'Telemetry emitted a non-allowlisted field.');
}

$reuseSelected = $events[array_search('reuse_selected', $eventNames, true)];
telemetryAssert(($reuseSelected['directReuseSchemaFingerprint'] ?? null) === 'strict-current', 'Direct-reuse telemetry must identify the strict context fingerprint.');
$exampleSelected = $events[array_search('example_selected', $eventNames, true)];
telemetryAssert(($exampleSelected['schemaVersionFingerprint'] ?? null) === 'global-current', 'Example telemetry must identify the global schema-version fingerprint.');

telemetryAssert($wrongScopeMatch === null, 'An approved warned candidate with a scope mismatch must still be rejected.');
foreach ([
    ['warned-direct', 'direct'],
    ['warned-example-unrated', 'example'],
    ['warned-example-unsure', 'example'],
] as $expectedRejection) {
    [$candidateId, $stage] = $expectedRejection;
    $candidateRejections = array_values(array_filter($events, static function (array $event) use ($candidateId, $stage): bool {
        return ($event['event'] ?? null) === 'reuse_candidate_rejected'
            && ($event['candidateId'] ?? null) === $candidateId
            && ($event['stage'] ?? null) === $stage;
    }));
    telemetryAssert(
        count($candidateRejections) === 1,
        "Candidate {$candidateId} at {$stage} must emit exactly one candidate-rejected event."
    );
    telemetryAssert(
        ($candidateRejections[0]['reason'] ?? null) === 'literal_value_warning',
        "Candidate {$candidateId} at {$stage} must retain the literal warning reason."
    );
}
$suppressionEvents = array_values(array_filter($events, static function (array $event): bool {
    return ($event['event'] ?? null) === 'reuse_suppressed'
        && ($event['candidateId'] ?? null) === 'warned-suppressed';
}));
telemetryAssert(
    count($suppressionEvents) === 1 && ($suppressionEvents[0]['reason'] ?? null) === 'explicit_suppression',
    'Suppression must retain its existing telemetry when the candidate also has a literal warning.'
);
$unsafeWarningEvents = array_values(array_filter($events, static function (array $event): bool {
    return ($event['event'] ?? null) === 'reuse_candidate_rejected'
        && ($event['candidateId'] ?? null) === 'warned-approved-unsafe';
}));
telemetryAssert(
    count($unsafeWarningEvents) === 1 && ($unsafeWarningEvents[0]['reason'] ?? null) === 'candidate_policy_failed',
    'SQL policy rejection must keep precedence over the warning even when the candidate is approved.'
);
telemetryAssert(
    count(array_filter($events, static function (array $event): bool {
        return ($event['event'] ?? null) === 'reuse_candidate_rejected'
            && ($event['reason'] ?? null) === 'literal_value_warning'
            && in_array($event['candidateId'] ?? null, ['warned-approved-unsafe', 'warned-approved-wrong-scope'], true);
    })) === 0,
    'Approval must not bypass SQL policy or scope compatibility and those failures must keep their existing reason.'
);
telemetryAssert(strpos((string)$encoded, 'RAW_LITERAL_MUST_NEVER_APPEAR') === false, 'Warning telemetry must not contain the literal value.');

fwrite(STDOUT, "QueryMemoryTelemetryTest passed\n");
