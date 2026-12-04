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
        if (!self::validTableMap($tables)) return [];
        try {
            $records = $this->validator->validate($sql, $tables);
        } catch (\Throwable $exception) {
            return [];
        }

        $warnings = [];
        try {
            foreach ($records as $record) {
                if (!is_array($record) || !is_string($record['column'] ?? null)
                    || !is_string($record['literal'] ?? null) || !is_array($record['sampledValues'] ?? null)) continue;
                $values = [];
                foreach ($record['sampledValues'] as $value) {
                    if (is_string($value)) $values[] = self::quoted($value);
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

    public function appendAskWarnings(array &$result, array &$evidence, array $params): void
    {
        if (!self::eligible($result, $params)) return;
        $internal = is_array($result['_askEvidence'] ?? null) ? $result['_askEvidence'] : [];
        if (!empty($internal['literalValueWarningChecked'])) {
            if (isset($internal['literalValueWarning']['count'])) {
                $evidence['confidenceEvidence']['literalValueWarning'] = $internal['literalValueWarning'];
            }
            return;
        }
        $result['_askEvidence'] = $internal;
        $result['_askEvidence']['literalValueWarningChecked'] = true;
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
        $result['_askEvidence']['literalValueWarning'] = $marker;
        if (!is_array($evidence['confidenceEvidence'] ?? null)) $evidence['confidenceEvidence'] = [];
        $evidence['confidenceEvidence']['literalValueWarning'] = $marker;
    }

    private static function eligible(array $result, array $params): bool
    {
        $sql = trim((string)($result['sql'] ?? ''));
        $route = (string)($result['route'] ?? '');
        $status = $result['validationSummary']['status'] ?? $result['_askEvidence']['validationStatus'] ?? null;
        $twoLane = !array_key_exists('nl2sqlTwoLaneEnabled', $params) || (bool)$params['nl2sqlTwoLaneEnabled'];
        return $sql !== ''
            && ($result['generationProvenance'] ?? null) === AskResponseContractService::PROVENANCE_AI_BUILT
            && strtolower(trim((string)($result['dataSource'] ?? ''))) === 'folio'
            && !array_key_exists('error', $result)
            && trim((string)($result['errorType'] ?? '')) === ''
            && !in_array($status, ['rejected', 'exhausted'], true)
            && $route === 'exploratory_legacy_freeform'
            && ($result['mode'] ?? null) === 'exploratory'
            && empty($result['_askEvidence']['compiledRoiFallback'])
            && $twoLane
            && empty($params['nl2sqlForceLegacy'])
            && ($result['routeReason'] ?? null) !== 'forced_legacy_mode';
    }

    private static function validTableMap(array $tables): bool
    {
        if ($tables === []) return false;
        foreach ($tables as $table => $pattern) {
            if (!is_string($table) || !is_array($pattern)) return false;
            foreach (['sampleValues', 'sampleComplete'] as $field) {
                if (!array_key_exists($field, $pattern)) continue;
                if (!is_array($pattern[$field])) return false;
                foreach ($pattern[$field] as $column => $value) {
                    if (!is_string($column) || ($field === 'sampleValues' && !is_array($value))
                        || ($field === 'sampleComplete' && !is_bool($value))) return false;
                    if ($field === 'sampleValues') {
                        $index = 0;
                        foreach ($value as $key => $sample) {
                            if ($key !== $index++ || !is_string($sample)) return false;
                        }
                    }
                }
            }
        }
        return true;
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
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
