<?php

require_once __DIR__ . '/SeedSqlLiteralDecoder.php';

function inventoryReportSplitSqlList(string $sql): array
{
    $parts = [];
    $start = 0;
    $depth = 0;
    $quoted = false;
    $length = strlen($sql);
    for ($index = 0; $index < $length; $index++) {
        $character = $sql[$index];
        if ($quoted) {
            if ($character === "'" && $index + 1 < $length && $sql[$index + 1] === "'") {
                $index++;
            } elseif ($character === "'") {
                $quoted = false;
            }
            continue;
        }
        if ($character === "'") {
            $quoted = true;
        } elseif ($character === '(') {
            $depth++;
        } elseif ($character === ')') {
            $depth--;
        } elseif ($character === ',' && $depth === 0) {
            $parts[] = trim(substr($sql, $start, $index - $start));
            $start = $index + 1;
        }
    }
    $parts[] = trim(substr($sql, $start));
    return $parts;
}

function inventoryReportSqlValue(string $expression)
{
    if (isset($expression[0]) && $expression[0] === "'") {
        $offset = 0;
        $value = seedReportPolicyScanQuotedValue($expression, $offset);
        if ($offset !== strlen($expression)) {
            throw new RuntimeException('Unexpected text after a migration string value.');
        }
        return seedReportPolicyDecode($value);
    }
    if (is_numeric($expression)) {
        return (int)$expression;
    }
    throw new RuntimeException('Unsupported report migration value: ' . $expression);
}

function inventoryReportNormalizeJsonValue($value)
{
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $nested) {
        $value[$key] = inventoryReportNormalizeJsonValue($nested);
    }
    $isList = $value === [] || array_keys($value) === range(0, count($value) - 1);
    if (!$isList) {
        ksort($value);
    }
    return $value;
}

function inventoryReportParseDefinition(string $statement): array
{
    $columnStart = strpos($statement, '(`slug`');
    $columnEnd = $columnStart === false ? false : strpos($statement, ')', $columnStart + 1);
    $selectStart = stripos($statement, 'SELECT', $columnEnd === false ? 0 : $columnEnd);
    $fromStart = strpos($statement, "\nFROM DUAL\nWHERE", $selectStart === false ? 0 : $selectStart);
    if ($columnStart === false || $columnEnd === false || $selectStart === false || $fromStart === false) {
        throw new RuntimeException('Could not locate the report columns and guarded SELECT values.');
    }

    $columnsSql = substr($statement, $columnStart + 1, $columnEnd - $columnStart - 1);
    $columns = array_map(function ($column) {
        return trim($column, " `\t\n\r\0\x0B");
    }, explode(',', $columnsSql));
    $valuesSql = substr($statement, $selectStart + 6, $fromStart - $selectStart - 6);
    $values = array_map('inventoryReportSqlValue', inventoryReportSplitSqlList($valuesSql));
    if (count($columns) !== count($values)) {
        throw new RuntimeException('Report migration columns and values do not align.');
    }
    $definition = array_combine($columns, $values);
    if (stripos(ltrim($statement), 'INSERT INTO `report_templates`') !== 0
        || !isset($definition['slug'])
        || strpos($statement, "\nFROM DUAL\nWHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = '"
            . str_replace("'", "''", (string)$definition['slug']) . "')") === false) {
        throw new RuntimeException('The inventory report statement is not a guarded report insert.');
    }
    return $definition;
}

function inventoryReportLoadDefinitions(string $migrationPath): array
{
    $migration = file_get_contents($migrationPath);
    if (!is_string($migration)) {
        throw new RuntimeException('Could not read the inventory report migration.');
    }
    $statements = app\services\MigrationService::splitSqlStatements($migration);
    if (!$statements) {
        throw new RuntimeException('The inventory report migration has no guarded inserts.');
    }

    $definitions = [];
    foreach ($statements as $statement) {
        $definition = inventoryReportParseDefinition($statement);
        $slug = $definition['slug'] ?? null;
        if (!is_string($slug) || $slug === '') {
            throw new RuntimeException('The inventory report migration has an empty report slug.');
        }
        if (array_key_exists($slug, $definitions)) {
            throw new RuntimeException('The inventory report migration repeats slug: ' . $slug);
        }
        $definitions[$slug] = $definition;
    }
    return $definitions;
}

function inventoryReportLoadDefinition(string $migrationPath): array
{
    $definitions = inventoryReportLoadDefinitions($migrationPath);
    if (count($definitions) !== 1) {
        throw new RuntimeException('The inventory report migration must contain one guarded insert.');
    }
    return reset($definitions);
}
