<?php

namespace yii\httpclient {
    class Client
    {
        public function createRequest() { return new Request(); }
    }

    class Request
    {
        public function setMethod($method) { return $this; }
        public function setUrl($url) { return $this; }
        public function setHeaders($headers) { return $this; }
        public function addOptions($options) { return $this; }
        public function setContent($content) { return $this; }

        public function send()
        {
            $fixture = array_shift(TestTransport::$responses);
            if ($fixture === null) {
                throw new \RuntimeException('No queued synthetic provider response.');
            }
            return new Response($fixture);
        }
    }

    class Response
    {
        public $isOk = true;
        public $statusCode = 200;
        public $content;
        public function __construct($text)
        {
            $this->content = json_encode(['candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => (string)$text]]],
            ]]]);
        }
    }

    class TestTransport
    {
        public static $responses = [];
    }
}

namespace {

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

use app\controllers\FolioQueryController;
use app\services\QueryMemoryService;
use yii\web\Application;
use yii\web\IdentityInterface;
use yii\httpclient\TestTransport;

final class QueryReplacementIdentity implements IdentityInterface
{
    private $id;
    public function __construct(int $id) { $this->id = $id; }
    public static function findIdentity($id) { return new self((int)$id); }
    public static function findIdentityByAccessToken($token, $type = null) { return null; }
    public function getId() { return $this->id; }
    public function getAuthKey() { return null; }
    public function validateAuthKey($authKey) { return false; }
}

final class QueryReplacementPreflightDatabase
{
    public $failures = 0;
    public $queries = [];
    public $identityAfterFirstFailure;

    public function createCommand($sql, $params = []): QueryReplacementPreflightCommand
    {
        return new QueryReplacementPreflightCommand($this, (string)$sql);
    }
}

final class QueryReplacementPreflightCommand
{
    private $db;
    private $sql;

    public function __construct(QueryReplacementPreflightDatabase $db, string $sql)
    {
        $this->db = $db;
        $this->sql = $sql;
    }

    public function execute(): int { return 1; }

    public function queryOne(): array
    {
        $this->db->queries[] = $this->sql;
        if ($this->db->failures > 0) {
            $this->db->failures--;
            if ($this->db->identityAfterFirstFailure !== null) {
                Yii::$app->user->setIdentity(new QueryReplacementIdentity((int)$this->db->identityAfterFirstFailure));
                $this->db->identityAfterFirstFailure = null;
            }
            throw new RuntimeException('ERROR: synthetic preflight failure');
        }
        return ['QUERY PLAN' => json_encode([['Plan' => ['Plan Rows' => 1, 'Total Cost' => 1.0]]])];
    }
}

final class QueryReplacementReviewRecorder
{
    public $records = [];
    public function recordGeneration(array $evidence): array
    {
        $this->records[] = $evidence;
        return [
            'generationId' => 'replacement-generation-' . count($this->records),
            'conversationId' => 'replacement-conversation',
        ];
    }
}

final class QueryReplacementLiteralValidator
{
    public $calls = [];

    public function validate(string $sql, array $tables = []): array
    {
        $this->calls[] = ['sql' => $sql, 'tables' => $tables];
        return [[
            'table' => 'orders.po_line__t', 'column' => 'order_format', 'literal' => 'Replacement',
            'sampledValues' => ['Print'], 'sampledCount' => 1,
        ]];
    }
}

final class QueryReplacementController extends FolioQueryController
{
    public $replacementResult = [];
    public $captured = [];
    public $reviewRecorder;
    public $warningService;

    protected function generateReplacementAiSql(
        string $question,
        string $generationPrompt,
        ?string $campus,
        ?int $userId
    ): array {
        $this->captured = compact('question', 'generationPrompt', 'campus', 'userId');
        return $this->replacementResult;
    }

    protected function administratorReviewService()
    {
        return $this->reviewRecorder;
    }

    protected function literalValueWarningService()
    {
        return $this->warningService ?: new \app\services\LiteralValueWarningService(null, function () { return []; });
    }
}

new Application([
    'id' => 'query-replacement-test',
    'basePath' => dirname(__DIR__),
    'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:'],
        'request' => ['cookieValidationKey' => 'query-replacement-test'],
        'user' => ['identityClass' => QueryReplacementIdentity::class, 'enableSession' => false],
        'cache' => null,
    ],
    'params' => [
        'maxQueryRows' => 100,
        'queryTimeoutMs' => 1800000,
        'schemaPath' => dirname(__DIR__) . '/data/folio_schema.json',
        'derivedPath' => dirname(__DIR__) . '/data/folio_derived_tables.json',
    ],
]);
Yii::$app->errorHandler->unregister();
Yii::$app->user->setIdentity(new QueryReplacementIdentity(17));

$db = Yii::$app->db;
$db->createCommand('CREATE TABLE query_jobs (id VARCHAR(36) PRIMARY KEY, user_id INTEGER, status VARCHAR(20), source VARCHAR(20), data_source VARCHAR(20), sql_text TEXT, sql_hash VARCHAR(64), metadata TEXT, params TEXT, completed_at DATETIME, created_at DATETIME)')->execute();
$db->createCommand('CREATE TABLE ai_report_generations (id VARCHAR(36) PRIMARY KEY, query_job_id VARCHAR(36), user_id INTEGER, original_question TEXT, generated_sql TEXT, sql_hash VARCHAR(64), provenance_json TEXT, created_at DATETIME)')->execute();
$db->createCommand('CREATE TABLE ai_query_feedback (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, generation_id VARCHAR(36), query_job_id VARCHAR(36), generated_sql TEXT, sql_hash VARCHAR(64), result_accuracy VARCHAR(20), feedback_note TEXT, data_source VARCHAR(20), scope_fingerprint VARCHAR(64), direct_reuse_schema_fingerprint VARCHAR(64), schema_version_fingerprint VARCHAR(64), reuse_suppressed INTEGER, replacement_generation_id VARCHAR(36), created_at DATETIME)')->execute();

function replacementAssert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$question = 'Show vendor receipt time for the last three fiscal years';
$rejectedSql = 'SELECT expense_class_code FROM report_expense_allocations';
$scope = ['campus' => 'Smith College'];
$scopeFingerprint = QueryMemoryService::scopeFingerprint('local', $scope);
$db->createCommand()->insert('query_jobs', [
    'id' => 'job-rejected',
    'user_id' => 17,
    'status' => 'completed',
    'source' => 'nl',
    'data_source' => 'local',
    'sql_text' => $rejectedSql,
    'sql_hash' => hash('sha256', $rejectedSql),
    'metadata' => json_encode(['resolvedContext' => $scope]),
])->execute();
$db->createCommand()->insert('ai_report_generations', [
    'id' => 'generation-rejected',
    'query_job_id' => 'job-rejected',
    'user_id' => 17,
    'original_question' => $question,
    'generated_sql' => $rejectedSql,
    'sql_hash' => hash('sha256', $rejectedSql . ' legacy-mismatch'),
    'provenance_json' => json_encode(['generationProvenance' => 'ai_built']),
])->execute();
$db->createCommand()->insert('ai_query_feedback', [
    'user_id' => 17,
    'generation_id' => 'generation-rejected',
    'query_job_id' => 'job-rejected',
    'generated_sql' => $rejectedSql,
    'sql_hash' => hash('sha256', $rejectedSql . ' legacy-mismatch'),
    'result_accuracy' => 'inaccurate',
    'feedback_note' => 'The vendor grouping was wrong.',
    'data_source' => 'local',
    'scope_fingerprint' => $scopeFingerprint,
    'reuse_suppressed' => 1,
])->execute();
$feedbackId = (int)$db->getLastInsertID();

function replacementController(array $result): QueryReplacementController
{
    $controller = new QueryReplacementController('folio-query', Yii::$app);
    $controller->replacementResult = $result;
    $controller->reviewRecorder = new QueryReplacementReviewRecorder();
    return $controller;
}

Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$sameController = replacementController([
    'sql' => $rejectedSql,
    'dataSource' => 'local',
    'mode' => 'exploratory',
    'generationProvenance' => 'ai_built',
]);
$same = $sameController->actionQueryFeedbackReplacement($feedbackId);
replacementAssert(($same['errorType'] ?? null) === 'sql_generation_failed', 'An identical replacement SQL hash must be rejected and exhaust this explicit replacement attempt.');
replacementAssert($db->createCommand('SELECT replacement_generation_id FROM ai_query_feedback WHERE id = :id', [':id' => $feedbackId])->queryScalar() === null, 'A rejected identical candidate must not create replacement lineage.');

$differentSql = 'SELECT fiscal_year FROM report_expense_allocations';
Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$controller = replacementController([
    'sql' => $differentSql,
    'dataSource' => 'local',
    'mode' => 'exploratory',
    'route' => 'exploratory_legacy_freeform',
    'routeReason' => 'feedback_replacement',
    'generationProvenance' => 'ai_built',
    'provenanceLabel' => 'AI-built',
]);
$replacement = $controller->actionQueryFeedbackReplacement($feedbackId);
replacementAssert(($replacement['sql'] ?? null) === $differentSql, 'A materially different safe replacement should pass the ordinary coordinator validation path.');
replacementAssert(($replacement['generationProvenance'] ?? null) === 'ai_built', 'Replacement provenance must remain AI-built.');
replacementAssert(($replacement['parentGenerationId'] ?? null) === 'generation-rejected', 'The response must expose rejected-generation parent lineage.');
replacementAssert(($controller->captured['question'] ?? null) === $question, 'The server must load the original question from feedback lineage.');
replacementAssert(($controller->captured['campus'] ?? null) === 'Smith College', 'The replacement must use the current authorized campus scope.');
replacementAssert(($controller->captured['userId'] ?? null) === 17, 'The replacement AI call must use authenticated user identity.');
replacementAssert(strpos($controller->captured['generationPrompt'] ?? '', hash('sha256', $rejectedSql)) !== false, 'Provider context must contain the stored rejected SQL hash.');
replacementAssert(strpos($controller->captured['generationPrompt'] ?? '', 'The vendor grouping was wrong.') !== false, 'Provider context must contain the stored feedback note.');
replacementAssert(stripos($controller->captured['generationPrompt'] ?? '', 'materially different') !== false, 'Provider context must explicitly require materially different SQL.');
replacementAssert(($controller->reviewRecorder->records[0]['parentGenerationId'] ?? null) === 'generation-rejected', 'Persisted replacement evidence must link to the rejected generation.');
replacementAssert($db->createCommand('SELECT replacement_generation_id FROM ai_query_feedback WHERE id = :id', [':id' => $feedbackId])->queryScalar() === ($replacement['generationId'] ?? null), 'Successful replacement generation must be stored on the feedback row.');

$overflowValues = [];
foreach (range(1, 1001) as $identifierNumber) {
    $overflowValues[] = sprintf('in%05d', $identifierNumber);
}
$db->createCommand()->update('ai_report_generations', [
    'original_question' => "Using the instance numbers below.\n" . implode("\n", $overflowValues),
], ['id' => 'generation-rejected'])->execute();
Yii::$app->params['nl2sqlTwoLaneEnabled'] = false;
Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$overflowController = replacementController([]);
$overflow = $overflowController->actionQueryFeedbackReplacement($feedbackId);
replacementAssert(($overflow['needsClarification'] ?? null) === true, 'Rollback replacement overflow must return the explicit-identifier clarification.');
replacementAssert(($overflow['clarificationType'] ?? null) === 'too_many_explicit_identifiers', 'Replacement overflow must retain the explicit identifier clarification type.');
replacementAssert(($overflow['routeReason'] ?? null) === 'too_many_explicit_identifiers', 'Replacement overflow must retain the explicit identifier reason.');
replacementAssert(strpos((string)($overflow['question'] ?? ''), '1000') !== false, 'Replacement overflow must name the 1,000 identifier limit.');
replacementAssert(($overflow['parentGenerationId'] ?? null) === 'generation-rejected', 'Replacement overflow must return the parent generation ID.');
replacementAssert($overflowController->captured === [], 'An over-limit stored question must stop before the replacement generation method.');
$replacementEvidence = $overflowController->reviewRecorder->records[0]['confidenceEvidence']['explicitReportRequest'] ?? [];
replacementAssert(count($replacementEvidence['identifiers']['instance_hrid'] ?? []) === 1000, 'Replacement evidence must retain the extracted request with exactly 1,000 HRIDs.');
replacementAssert(($replacementEvidence['clarificationReason'] ?? null) === 'too_many_explicit_identifiers', 'Replacement evidence must retain the trusted overflow reason.');

Yii::$app->params['nl2sqlTwoLaneEnabled'] = true;
Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$twoLaneOverflowController = replacementController([]);
$twoLaneOverflow = $twoLaneOverflowController->actionQueryFeedbackReplacement($feedbackId);
replacementAssert(($twoLaneOverflow['errorType'] ?? null) === 'configured_resource_limit', 'Two-lane replacement overflow must return the configured resource-limit response.');
replacementAssert(($twoLaneOverflow['routeReason'] ?? null) === 'too_many_explicit_identifiers', 'Two-lane replacement overflow must retain the explicit identifier reason.');
replacementAssert(($twoLaneOverflow['parentGenerationId'] ?? null) === 'generation-rejected', 'Two-lane replacement overflow must return the parent generation ID.');
replacementAssert($twoLaneOverflowController->captured === [], 'Two-lane replacement overflow must stop before fresh generation.');
$twoLaneReplacementEvidence = $twoLaneOverflowController->reviewRecorder->records[0]['confidenceEvidence']['explicitReportRequest'] ?? [];
replacementAssert(count($twoLaneReplacementEvidence['identifiers']['instance_hrid'] ?? []) === 1000, 'Two-lane replacement evidence must retain the extracted request.');

Yii::$app->user->setIdentity(new QueryReplacementIdentity(18));
Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$forbidden = replacementController(['sql' => $differentSql, 'dataSource' => 'local'])
    ->actionQueryFeedbackReplacement($feedbackId);
replacementAssert(Yii::$app->response->statusCode === 403 && isset($forbidden['error']), 'Only the feedback owner may request replacement SQL.');

Yii::$app->user->setIdentity(new QueryReplacementIdentity(17));
$db->createCommand()->insert('ai_query_feedback', [
    'user_id' => 17,
    'generation_id' => 'generation-rejected',
    'query_job_id' => 'job-rejected',
    'generated_sql' => $rejectedSql,
    'sql_hash' => hash('sha256', $rejectedSql),
    'result_accuracy' => 'accurate',
    'feedback_note' => null,
    'data_source' => 'local',
    'scope_fingerprint' => $scopeFingerprint,
    'reuse_suppressed' => 0,
])->execute();
$accurateId = (int)$db->getLastInsertID();
Yii::$app->request->setBodyParams(['resolvedContext' => $scope]);
$notInaccurate = replacementController(['sql' => $differentSql, 'dataSource' => 'local'])
    ->actionQueryFeedbackReplacement($accurateId);
replacementAssert(Yii::$app->response->statusCode === 409 && isset($notInaccurate['error']), 'Only Inaccurate suppressed feedback may request replacement SQL.');

$replacementQuestion = 'Show synthetic inventory items at Smith College';
$memorySql = 'SELECT id FROM inventory.item__t';
$schemaMetadata = \app\services\FolioSchemaService::getMetadata();
$folioScope = ['campus' => 'Smith College'];
$folioScopeFingerprint = QueryMemoryService::scopeFingerprint('folio', $folioScope);
$memoryVersionFingerprint = QueryMemoryService::schemaVersionFingerprint($schemaMetadata);
$db->createCommand()->insert('query_jobs', [
    'id' => 'job-memory-owner-17',
    'user_id' => 17,
    'status' => 'completed',
    'source' => 'nl',
    'data_source' => 'folio',
    'sql_text' => $memorySql,
    'sql_hash' => hash('sha256', $memorySql),
    'metadata' => json_encode(['originalPrompt' => $replacementQuestion, 'resolvedContext' => $folioScope]),
])->execute();
$db->createCommand()->insert('ai_report_generations', [
    'id' => 'generation-memory-owner-17',
    'query_job_id' => 'job-memory-owner-17',
    'user_id' => 17,
    'original_question' => $replacementQuestion,
    'generated_sql' => $memorySql,
    'sql_hash' => hash('sha256', $memorySql),
    'provenance_json' => json_encode([
        'generationProvenance' => 'ai_built',
        'schemaMetadata' => $schemaMetadata,
    ]),
])->execute();
$db->createCommand()->insert('ai_query_feedback', [
    'user_id' => 17,
    'generation_id' => 'generation-memory-owner-17',
    'query_job_id' => 'job-memory-owner-17',
    'generated_sql' => $memorySql,
    'sql_hash' => hash('sha256', $memorySql),
    'result_accuracy' => 'accurate',
    'data_source' => 'folio',
    'scope_fingerprint' => $folioScopeFingerprint,
    'schema_version_fingerprint' => $memoryVersionFingerprint,
    'reuse_suppressed' => 0,
])->execute();

$folioRejectedSql = 'SELECT rejected_column FROM inventory.item__t';
$db->createCommand()->insert('query_jobs', [
    'id' => 'job-folio-rejected',
    'user_id' => 17,
    'status' => 'completed',
    'source' => 'nl',
    'data_source' => 'folio',
    'sql_text' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'metadata' => json_encode(['originalPrompt' => $replacementQuestion, 'resolvedContext' => $folioScope]),
])->execute();
$db->createCommand()->insert('ai_report_generations', [
    'id' => 'generation-folio-rejected',
    'query_job_id' => 'job-folio-rejected',
    'user_id' => 17,
    'original_question' => $replacementQuestion,
    'generated_sql' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'provenance_json' => json_encode([
        'generationProvenance' => 'ai_built',
        'schemaMetadata' => $schemaMetadata,
    ]),
])->execute();
$db->createCommand()->insert('ai_query_feedback', [
    'user_id' => 17,
    'generation_id' => 'generation-folio-rejected',
    'query_job_id' => 'job-folio-rejected',
    'generated_sql' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'result_accuracy' => 'inaccurate',
    'feedback_note' => 'Synthetic rejected replacement fixture.',
    'data_source' => 'folio',
    'scope_fingerprint' => $folioScopeFingerprint,
    'reuse_suppressed' => 1,
])->execute();
$folioFeedbackId = (int)$db->getLastInsertID();

Yii::$app->params['geminiApiKey'] = 'synthetic-test-key';
Yii::$app->params['geminiModel'] = 'synthetic-test-model';
Yii::$app->params['aiProvider'] = 'gemini';
$preflightDb = new QueryReplacementPreflightDatabase();
$preflightDb->failures = 1;
$preflightDb->identityAfterFirstFailure = 99;
Yii::$app->set('folioDb', $preflightDb);
TestTransport::$responses = ["```sql\n{$memorySql}\n```\nSynthetic SQL.\nDATA SOURCE: folio"];
Yii::$app->request->setBodyParams(['resolvedContext' => $folioScope]);
$exhaustedReplacementController = replacementController([
    'sql' => 'SELECT initial_column FROM inventory.item__t',
    'dataSource' => 'folio',
    'mode' => 'exploratory',
    'route' => 'exploratory_legacy_freeform',
    'routeReason' => 'feedback_replacement',
    'generationProvenance' => 'ai_built',
    'repairAttempts' => 2,
    '_askEvidence' => ['freshGenerationAttempts' => 0],
]);
$exhaustedReplacement = $exhaustedReplacementController->actionQueryFeedbackReplacement($folioFeedbackId);
replacementAssert(($exhaustedReplacement['sql'] ?? null) === $memorySql, 'A replacement exhausted in preflight must run one fresh retry and return its queued SQL.');
replacementAssert(($exhaustedReplacementController->captured['userId'] ?? null) === 17, 'The replacement candidate must use the feedback owner identity.');
replacementAssert(count($preflightDb->queries) === 2, 'Replacement preflight must check the rejected candidate and its fresh retry.');
replacementAssert(
    ($exhaustedReplacementController->reviewRecorder->records[0]['confidenceEvidence']['queryMemoryExamples'][0]['rankTier'] ?? null) === 'same_user_accurate',
    'The replacement fresh retry must select query-memory examples using the feedback owner identity.'
);
replacementAssert(($exhaustedReplacement['parentGenerationId'] ?? null) === 'generation-folio-rejected', 'Preflight-exhausted replacement must retain its rejected-generation lineage.');
$storedFolioReplacementGeneration = $db->createCommand(
    'SELECT replacement_generation_id FROM ai_query_feedback WHERE id = :id',
    [':id' => $folioFeedbackId]
)->queryScalar();
replacementAssert($storedFolioReplacementGeneration === ($exhaustedReplacement['generationId'] ?? null), 'A successful fresh retry must retain replacement ownership and lineage storage.');

$warningJobId = 'job-folio-warning-rejected';
$warningGenerationId = 'generation-folio-warning-rejected';
$db->createCommand()->insert('query_jobs', [
    'id' => $warningJobId,
    'user_id' => 17,
    'status' => 'completed',
    'source' => 'nl',
    'data_source' => 'folio',
    'sql_text' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'metadata' => json_encode(['originalPrompt' => $replacementQuestion, 'resolvedContext' => $folioScope]),
])->execute();
$db->createCommand()->insert('ai_report_generations', [
    'id' => $warningGenerationId,
    'query_job_id' => $warningJobId,
    'user_id' => 17,
    'original_question' => $replacementQuestion,
    'generated_sql' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'provenance_json' => json_encode(['generationProvenance' => 'ai_built']),
])->execute();
$db->createCommand()->insert('ai_query_feedback', [
    'user_id' => 17,
    'generation_id' => $warningGenerationId,
    'query_job_id' => $warningJobId,
    'generated_sql' => $folioRejectedSql,
    'sql_hash' => hash('sha256', $folioRejectedSql),
    'result_accuracy' => 'inaccurate',
    'feedback_note' => 'Synthetic request for replacement warning.',
    'data_source' => 'folio',
    'scope_fingerprint' => $folioScopeFingerprint,
    'reuse_suppressed' => 1,
])->execute();
$warningFeedbackId = (int)$db->getLastInsertID();
$replacementWarningSql = "SELECT pl.id FROM orders.po_line__t pl WHERE pl.order_format = 'Replacement'";
$replacementWarningRecorder = new QueryReplacementLiteralValidator();
$replacementWarningController = replacementController([
    'sql' => $replacementWarningSql,
    'dataSource' => 'folio',
    'mode' => 'exploratory',
    'route' => 'exploratory_legacy_freeform',
    'routeReason' => 'feedback_replacement',
    'generationProvenance' => 'ai_built',
]);
$replacementWarningController->warningService = new \app\services\LiteralValueWarningService(
    $replacementWarningRecorder,
    function () { return ['orders.po_line__t' => ['sampleValues' => ['order_format' => ['Print']], 'sampleComplete' => ['order_format' => true]]]; }
);
Yii::$app->user->setIdentity(new QueryReplacementIdentity(17));
Yii::$app->request->setBodyParams(['resolvedContext' => $folioScope]);
$replacementWarning = $replacementWarningController->actionQueryFeedbackReplacement($warningFeedbackId);
replacementAssert(($replacementWarning['sql'] ?? null) === $replacementWarningSql, 'The warned replacement must return its own final SQL.');
replacementAssert(count($replacementWarning['warnings'] ?? []) === 1, 'A replacement generation must receive its own literal warning.');
replacementAssert(($replacementWarningRecorder->calls[0]['sql'] ?? null) === $replacementWarningSql, 'Replacement warning validation must use the public final SQL.');
replacementAssert(($replacementWarningController->reviewRecorder->records[0]['confidenceEvidence']['literalValueWarning'] ?? null) === ['count' => 1], 'Replacement evidence must persist its warning count.');

$replacementWarningController->replacementResult['sql'] = $folioRejectedSql;
Yii::$app->user->setIdentity(new QueryReplacementIdentity(17));
Yii::$app->request->setBodyParams(['resolvedContext' => $folioScope]);
$repeatedRejectedReplacement = $replacementWarningController->actionQueryFeedbackReplacement($warningFeedbackId);
replacementAssert(($repeatedRejectedReplacement['errorType'] ?? null) === 'sql_generation_failed', 'A replacement retry must still reject the original SQL fingerprint.');
replacementAssert(count($replacementWarningRecorder->calls) === 1, 'Rejected repeated SQL must not run the literal warning validator.');

echo "FolioQueryController query replacement test passed\n";
}
