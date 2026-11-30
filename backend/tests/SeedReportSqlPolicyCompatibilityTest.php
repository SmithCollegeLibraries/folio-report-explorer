<?php

defined('YII_ENV') or define('YII_ENV', 'test');
defined('YII_DEBUG') or define('YII_DEBUG', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';
require_once __DIR__ . '/../services/FolioSchemaService.php';
require_once __DIR__ . '/../services/SqlBuilderService.php';
require_once __DIR__ . '/../services/LdpSqlPolicyService.php';

use app\commands\ExportWorkerController;
use app\models\QueryJob;
use app\models\ReportTemplate;
use app\services\LdpSqlPolicyService;

class SeedReportPolicyTemplate extends ReportTemplate
{
    public $slug;
    public $sql_template;
    public $parameters;
    public $default_limit;
}

class SeedReportPolicyJob extends QueryJob
{
    public $sql;

    public function __get($name)
    {
        return $name === 'sql_text' ? $this->sql : parent::__get($name);
    }

    public function getDecodedMetadata(): array
    {
        return [];
    }
}

function seedReportPolicyDecode(string $value): string
{
    $value = str_replace("''", "'", $value);
    return preg_replace_callback('/\\\\(.)/s', function ($matches) {
        switch ($matches[1]) {
            case '0': return "\0";
            case 'b': return "\x08";
            case 'n': return "\n";
            case 'r': return "\r";
            case 't': return "\t";
            case 'Z': return "\x1a";
            default: return $matches[1];
        }
    }, $value);
}

function seedReportPolicyAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$seedSql = file_get_contents(__DIR__ . '/../../mysql/seed_reports.sql');
$pattern = <<<'REGEX'
/REPLACE INTO `report_templates`.*?VALUES\s*\(\s*(\d+)\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*'((?:\\.|''|[^'])*)'\s*,\s*(\d+)/s
REGEX;
preg_match_all($pattern, $seedSql, $matches, PREG_SET_ORDER);
seedReportPolicyAssertSame(12, count($matches), 'Read every baseline SQL report template.');

$worker = (new ReflectionClass(ExportWorkerController::class))->newInstanceWithoutConstructor();
$prepareExportSql = new ReflectionMethod(ExportWorkerController::class, 'prepareExportSql');
$prepareExportSql->setAccessible(true);

foreach ($matches as $match) {
    $report = new SeedReportPolicyTemplate();
    $report->slug = seedReportPolicyDecode($match[2]);
    $report->sql_template = seedReportPolicyDecode($match[6]);
    $report->parameters = seedReportPolicyDecode($match[7]);
    $report->default_limit = (int) $match[8];
    $bound = $report->bindParams([]);
    $job = new SeedReportPolicyJob();
    $job->sql = $bound['sql'];
    $exportSql = $prepareExportSql->invoke($worker, $job, 500000);
    LdpSqlPolicyService::validateExportSql($bound['sql'], $exportSql);
}

fwrite(STDOUT, "Baseline report SQL policy compatibility passed (12 templates).\n");
