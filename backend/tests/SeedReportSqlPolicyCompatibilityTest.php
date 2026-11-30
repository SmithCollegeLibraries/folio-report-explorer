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
    $decoded = '';
    $length = strlen($value);
    for ($index = 0; $index < $length; $index++) {
        if ($value[$index] !== '\\' || $index + 1 >= $length) {
            $decoded .= $value[$index];
            continue;
        }

        $index++;
        switch ($value[$index]) {
            case '0': $decoded .= "\0"; break;
            case 'b': $decoded .= "\x08"; break;
            case 'n': $decoded .= "\n"; break;
            case 'r': $decoded .= "\r"; break;
            case 't': $decoded .= "\t"; break;
            case 'Z': $decoded .= "\x1a"; break;
            default: $decoded .= $value[$index]; break;
        }
    }
    return $decoded;
}

function seedReportPolicyAssertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function seedReportPolicyFail(string $message): void
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function seedReportPolicyParseValues(string $statement, int $statementNumber): array
{
    $valuesOffset = strpos($statement, 'VALUES');
    $rowStart = $valuesOffset === false ? false : strpos($statement, '(', $valuesOffset + 6);
    if ($rowStart === false) {
        seedReportPolicyFail("Report statement {$statementNumber} has no VALUES row.");
    }

    $values = [];
    $length = strlen($statement);
    $offset = $rowStart + 1;
    for ($field = 0; $field < 8; $field++) {
        while ($offset < $length && ctype_space($statement[$offset])) {
            $offset++;
        }
        if ($offset >= $length || $statement[$offset] === ')') {
            seedReportPolicyFail("Report statement {$statementNumber} has fewer than eight values.");
        }

        $quoted = $statement[$offset] === "'";
        if ($quoted) {
            $offset++;
            $value = '';
            $closed = false;
            while ($offset < $length) {
                $character = $statement[$offset];
                if ($character === '\\' && $offset + 1 < $length) {
                    $value .= $character . $statement[$offset + 1];
                    $offset += 2;
                    continue;
                }
                if ($character === "'") {
                    if ($offset + 1 < $length && $statement[$offset + 1] === "'") {
                        $value .= "''";
                        $offset += 2;
                        continue;
                    }
                    $offset++;
                    $closed = true;
                    break;
                }
                $value .= $character;
                $offset++;
            }
            if (!$closed) {
                seedReportPolicyFail("Report statement {$statementNumber} has an unterminated string value.");
            }
        } else {
            $valueStart = $offset;
            while ($offset < $length && $statement[$offset] !== ',' && $statement[$offset] !== ')') {
                $offset++;
            }
            $value = trim(substr($statement, $valueStart, $offset - $valueStart));
            if ($value === '') {
                seedReportPolicyFail("Report statement {$statementNumber} has an empty scalar value.");
            }
        }
        $values[] = ['quoted' => $quoted, 'value' => $value];

        while ($offset < $length && ctype_space($statement[$offset])) {
            $offset++;
        }
        if ($field < 7 && $offset < $length && $statement[$offset] === ',') {
            $offset++;
            continue;
        }
        if ($field === 7 && $offset < $length
            && ($statement[$offset] === ',' || $statement[$offset] === ')')) {
            return $values;
        }
        seedReportPolicyFail("Report statement {$statementNumber} has an invalid VALUES separator.");
    }

    return $values;
}

function seedReportPolicyStringValue(array $values, int $index, int $statementNumber): string
{
    if (!isset($values[$index]) || !$values[$index]['quoted']) {
        seedReportPolicyFail("Report statement {$statementNumber} is missing string value {$index}.");
    }
    return seedReportPolicyDecode($values[$index]['value']);
}

$seedSql = file_get_contents(__DIR__ . '/../../mysql/seed_reports.sql');
if (!is_string($seedSql)) {
    seedReportPolicyFail('Could not read the baseline SQL report templates.');
}
$statements = explode('REPLACE INTO `report_templates`', $seedSql);
array_shift($statements);
$matches = [];
foreach ($statements as $index => $statement) {
    $matches[] = seedReportPolicyParseValues($statement, $index + 1);
}
seedReportPolicyAssertSame(12, count($matches), 'Read every baseline SQL report template.');

$worker = (new ReflectionClass(ExportWorkerController::class))->newInstanceWithoutConstructor();
$prepareExportSql = new ReflectionMethod(ExportWorkerController::class, 'prepareExportSql');
$prepareExportSql->setAccessible(true);

foreach ($matches as $index => $match) {
    $statementNumber = $index + 1;
    if (!isset($match[0], $match[1], $match[5], $match[6], $match[7])
        || $match[0]['quoted'] || !$match[1]['quoted'] || !$match[5]['quoted']
        || !$match[6]['quoted'] || $match[7]['quoted']) {
        seedReportPolicyFail("Report statement {$statementNumber} does not have the expected values.");
    }
    $report = new SeedReportPolicyTemplate();
    $report->slug = seedReportPolicyStringValue($match, 1, $statementNumber);
    $report->sql_template = seedReportPolicyStringValue($match, 5, $statementNumber);
    $report->parameters = seedReportPolicyStringValue($match, 6, $statementNumber);
    $report->default_limit = (int) $match[7]['value'];
    $bound = $report->bindParams([]);
    $job = new SeedReportPolicyJob();
    $job->sql = $bound['sql'];
    $exportSql = $prepareExportSql->invoke($worker, $job, 500000);
    LdpSqlPolicyService::validateExportSql($bound['sql'], $exportSql);
}

fwrite(STDOUT, "Baseline report SQL policy compatibility passed (12 templates).\n");
