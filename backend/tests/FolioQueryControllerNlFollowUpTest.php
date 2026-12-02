<?php

namespace yii\web {
    class Controller
    {
        public function __construct($id = null, $module = null, $config = [])
        {
        }

        public function behaviors()
        {
            return [];
        }
    }

    class Response
    {
        public const FORMAT_JSON = 'json';
    }
}

namespace app\models {
    class DummyIdentity
    {
        public function getId()
        {
            return 1;
        }

        public function isAdmin()
        {
            return false;
        }
    }

    class QueryJob
    {
        public static $jobs = [];

        public $id;
        public $name;
        public $sql_text;
        public $status;
        public $user_id;
        public $result_columns;
        public $metadata;

        public static function findOne($id)
        {
            return self::$jobs[$id] ?? null;
        }

        public function getDecodedColumns()
        {
            return json_decode($this->result_columns ?: '[]', true) ?: [];
        }
    }
}

namespace app\services {
    class FolioSchemaService {}
    class SqlBuilderService {}
    class GeminiService
    {
        public const NL2SQL_TELEMETRY_CATEGORY = 'nl2sql.telemetry';
    }
    class SettingsService {}
    class DatabaseRetryService {}
    class IndexRecommendationService {}
    class Nl2sqlRuntimePreflightService {}
    class SqlPreflightService {}
}

namespace Firebase\JWT {
    class JWT {}
}

namespace {
    if (!defined('YII_ENV')) {
        define('YII_ENV', 'test');
    }

    class Yii
    {
        public static $app;

        public static function warning($message, $category = 'application')
        {
        }
    }

    final class FakeFollowUpResponse
    {
        public $statusCode = 200;
        public $format;
    }

    function assertSameValue($expected, $actual, string $message): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
            exit(1);
        }
    }

    function assertContainsText(string $needle, string $haystack, string $message): void
    {
        if (strpos($haystack, $needle) === false) {
            fwrite(STDERR, $message . "\nMissing text: {$needle}\n");
            exit(1);
        }
    }

    $controllerPath = __DIR__ . '/../controllers/FolioQueryController.php';
    if (!file_exists($controllerPath)) {
        fwrite(STDERR, "FolioQueryController is missing at {$controllerPath}\n");
        exit(1);
    }

    require_once __DIR__ . '/../services/HistoryGroupKeyService.php';
    require_once $controllerPath;

    Yii::$app = (object) [
        'response' => new FakeFollowUpResponse(),
        'user' => (object) ['isGuest' => true, 'id' => null, 'identity' => null],
    ];

    $controller = new \app\controllers\FolioQueryController('folio-query', null);

    $normalize = new ReflectionMethod($controller, 'normalizeFollowUpContext');
    $build = new ReflectionMethod($controller, 'buildFollowUpPrompt');
    $normalize->setAccessible(true);
    $build->setAccessible(true);

    $context = $normalize->invoke($controller, [
        'previousPrompt' => 'Please provide a list of titles with the location MRBC Reference Collection containing only records for which the MRBC Reference Collection is the only holding location in the 5 Colleges.',
        'previousSql' => 'SELECT inst.title FROM inventory.instance__t inst',
        'previousColumns' => ['title'],
        'source' => 'ask',
        'previousAssumptions' => [[
            'key' => 'purchase_date_basis',
            'label' => 'Purchase date basis',
            'value' => 'payment_date',
            'explanation' => 'Purchases are assigned to the payment date.',
            'correctionExample' => 'Use invoice date instead.',
            'source' => 'default',
            'untrustedExtraField' => 'must not survive',
        ]],
    ]);
    $expandedPrompt = $build->invoke(
        $controller,
        'Provide the same list and include instance numbers and call numbers.',
        $context
    );

    assertContainsText('Previous request:', $expandedPrompt, 'Expanded follow-up prompt should label the previous user request.');
    assertContainsText('MRBC Reference Collection', $expandedPrompt, 'Expanded follow-up prompt should include the previous request.');
    assertContainsText('SELECT inst.title FROM inventory.instance__t inst', $expandedPrompt, 'Expanded follow-up prompt should include the previous SQL.');
    assertContainsText('Previous result columns: title', $expandedPrompt, 'Expanded follow-up prompt should include prior result columns.');
    assertContainsText('Follow-up request:', $expandedPrompt, 'Expanded follow-up prompt should label the follow-up request.');
    assertContainsText('include instance numbers and call numbers', $expandedPrompt, 'Expanded follow-up prompt should include the follow-up request.');
    assertContainsText('Preserve all previous filters, joins, CTEs, and result-set semantics unless the follow-up request explicitly changes them.', $expandedPrompt, 'Expanded follow-up prompt should preserve prior query semantics.');
    assertSameValue(false, isset($context['previousAssumptions'][0]['untrustedExtraField']), 'Follow-up assumptions should whitelist known fields only.');
    assertContainsText('Previous documented interpretations:', $expandedPrompt, 'Expanded follow-up prompt should label previous documented interpretations.');
    assertContainsText('purchase_date_basis', $expandedPrompt, 'Expanded follow-up prompt should preserve assumption keys.');
    assertContainsText('payment_date', $expandedPrompt, 'Expanded follow-up prompt should preserve assumption values.');
    assertContainsText('The follow-up request overrides any previous documented interpretation that addresses the same concept.', $expandedPrompt, 'Expanded follow-up prompt should make corrections override keyed interpretations.');
    assertContainsText('SELECT inst.title FROM inventory.instance__t inst', $expandedPrompt, 'The generation prompt should remain expanded with previous SQL.');

    $completed = new \app\models\QueryJob();
    $completed->id = 'done-job';
    $completed->name = 'Original MRBC title list';
    $completed->sql_text = 'SELECT inst.title FROM inventory.instance__t inst';
    $completed->status = 'completed';
    $completed->user_id = 1;
    $completed->result_columns = json_encode(['title']);
    $completed->metadata = json_encode([
        'askAiProvenance' => [
            'generationId' => 'generation-from-history-job',
        ],
    ]);
    \app\models\QueryJob::$jobs = ['done-job' => $completed];
    Yii::$app->response->statusCode = 200;

    $historyContext = $normalize->invoke($controller, [
        'jobId' => 'done-job',
        'source' => 'history',
        'parentGenerationId' => 'spoofed-client-generation',
    ]);

    assertSameValue('history', $historyContext['source'] ?? null, 'History follow-up context should preserve the history source.');
    assertSameValue('Original MRBC title list', $historyContext['previousPrompt'] ?? null, 'History follow-up context should use the job name as the previous prompt.');
    assertSameValue('SELECT inst.title FROM inventory.instance__t inst', $historyContext['previousSql'] ?? null, 'History follow-up context should use stored job SQL.');
    assertSameValue(['title'], $historyContext['previousColumns'] ?? null, 'History follow-up context should expose stored result columns.');
    assertSameValue('generation-from-history-job', $historyContext['parentGenerationId'] ?? null, 'History follow-up lineage must come from server-written job provenance, not client context.');
    $resolveParent = new ReflectionMethod($controller, 'resolveAskParentGenerationId');
    $resolveParent->setAccessible(true);
    assertSameValue(
        'generation-from-history-job',
        $resolveParent->invoke(
            $controller,
            ['parentGenerationId' => 'spoofed-client-generation'],
            $historyContext
        ),
        'Server-written history lineage must override a client-supplied parent generation.'
    );
    assertSameValue(
        'generation-from-current-result',
        $resolveParent->invoke(
            $controller,
            ['parentGenerationId' => 'generation-from-current-result'],
            ['source' => 'ask']
        ),
        'Current Ask follow-ups must carry the top-level parent generation supplied by the current result.'
    );

    $longPrompt = 'Please provide a list of titles with the location MRBC Reference Collection containing only records for which the MRBC Reference Collection is the only holding location in the 5 Colleges.';
    $truncated = new \app\models\QueryJob();
    $truncated->id = 'truncated-job';
    $truncated->name = 'Please provide a list of titles with the location MRBC Reference Collection...';
    $truncated->sql_text = 'SELECT inst.title FROM inventory.instance__t inst';
    $truncated->status = 'completed';
    $truncated->user_id = 1;
    $truncated->result_columns = json_encode(['title']);
    $truncated->metadata = json_encode(['originalPrompt' => $longPrompt]);
    \app\models\QueryJob::$jobs = ['truncated-job' => $truncated];
    Yii::$app->response->statusCode = 200;

    $truncatedContext = $normalize->invoke($controller, [
        'jobId' => 'truncated-job',
        'source' => 'history',
    ]);

    assertSameValue($longPrompt, $truncatedContext['previousPrompt'] ?? null, 'History follow-up context should recover long original prompts from metadata.');

    Yii::$app->response->statusCode = 200;
    $missingContext = $normalize->invoke($controller, [
        'jobId' => 'missing-job',
        'source' => 'history',
    ]);
    assertSameValue(null, $missingContext, 'Missing history jobs should not return a follow-up context.');
    assertSameValue(404, Yii::$app->response->statusCode, 'Missing history jobs should set a 404 response.');

    $running = new \app\models\QueryJob();
    $running->id = 'running-job';
    $running->name = 'Running query';
    $running->sql_text = 'SELECT 1';
    $running->status = 'running';
    $running->user_id = 1;
    \app\models\QueryJob::$jobs = ['running-job' => $running];
    Yii::$app->response->statusCode = 200;

    $runningContext = $normalize->invoke($controller, [
        'jobId' => 'running-job',
        'source' => 'history',
    ]);
    assertSameValue(null, $runningContext, 'Non-completed history jobs should not return a follow-up context.');
    assertSameValue(409, Yii::$app->response->statusCode, 'Non-completed history jobs should set a 409 response.');

    fwrite(STDOUT, "FolioQueryController NL follow-up test passed\n");
}
