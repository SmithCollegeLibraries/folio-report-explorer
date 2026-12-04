<?php

namespace app\services;

require_once __DIR__ . '/LiteralValueValidatorService.php';

class LiteralValueWarningService
{
    private $validator;
    private $patternLoader;

    public function __construct($validator = null, $patternLoader = null)
    {
        $this->validator = $validator ?: new LiteralValueValidatorService();
        $this->patternLoader = $patternLoader === null
            ? [FolioSchemaService::class, 'loadDataPatterns']
            : $patternLoader;
    }

    public function warningsFor(string $sql, array $tables): array
    {
        try {
            $records = $this->validator->validate($sql, $tables);
        } catch (\Throwable $exception) {
            return [];
        }

        $warnings = [];
        try {
            foreach ($records as $record) {
                if (!is_array($record) || !is_string($record['column'] ?? null)
                    || !is_string($record['literal'] ?? null) || !is_array($record['sampledValues'] ?? null)) return [];
                $values = [];
                foreach ($record['sampledValues'] as $value) {
                    if (!is_string($value)) return [];
                    $values[] = self::quoted($value);
                }
                $shown = count($values);
                $sampledCount = max($shown, (int)($record['sampledCount'] ?? $shown));
                if ($sampledCount > $shown) $values[] = 'and ' . ($sampledCount - $shown) . ' more';
                $column = str_replace('_', ' ', $record['column']);
                $literal = self::quoted($record['literal']);
                $warnings[] = "These results may be wrong. The filter includes {$literal} for {$column}, but the latest complete sample of {$column} contained only: "
                    . implode(', ', $values) . ". {$literal} may belong to a different field. Try rewording your question (for example, name the field you mean), or mark these results as not accurate.";
            }
        } catch (\Throwable $exception) {
            return [];
        }
        return $warnings;
    }

    public function appendAskWarnings(array &$result, array &$evidence, bool $twoLaneEnabled, bool $forcedLegacy): void
    {
        if (!self::eligible($result, $evidence, $twoLaneEnabled, $forcedLegacy)) return;
        if (!is_callable($this->patternLoader)) return;
        try {
            $tables = call_user_func($this->patternLoader);
        } catch (\Throwable $exception) {
            return;
        }
        if (!is_array($tables)) return;
        $warnings = $this->warningsFor((string)$result['sql'], $tables);
        if ($warnings === []) return;
        $result['warnings'] = array_merge(is_array($result['warnings'] ?? null) ? $result['warnings'] : [], $warnings);
        $marker = ['count' => count($warnings)];
        if (!is_array($evidence['confidenceEvidence'] ?? null)) $evidence['confidenceEvidence'] = [];
        $evidence['confidenceEvidence']['literalValueWarning'] = $marker;
    }

    private static function eligible(array $result, array $evidence, bool $twoLaneEnabled, bool $forcedLegacy): bool
    {
        $sql = trim((string)($result['sql'] ?? ''));
        $route = (string)($result['route'] ?? '');
        return $sql !== ''
            && isset($evidence['generatedSql'])
            && ($result['generationProvenance'] ?? null) === AskResponseContractService::PROVENANCE_AI_BUILT
            && strtolower(trim((string)($result['dataSource'] ?? ''))) === 'folio'
            && in_array($route, ['exploratory_legacy_freeform', 'exploratory'], true)
            && ($result['mode'] ?? null) === 'exploratory'
            && empty($result['_askEvidence']['compiledRoiFallback'])
            && $twoLaneEnabled
            && !$forcedLegacy
            && ($result['routeReason'] ?? null) !== 'forced_legacy_mode';
    }

    private static function quoted(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = function_exists('mb_convert_encoding')
                ? mb_convert_encoding($value, 'UTF-8', 'UTF-8')
                : "\u{FFFD}";
        }
        $value = preg_replace('/[\x00-\x1F\x7F-\x9F]/u', "\u{FFFD}", $value);
        if (mb_strlen($value, 'UTF-8') > 80) $value = mb_substr($value, 0, 80, 'UTF-8') . '…';
        return "'" . $value . "'";
    }
}
