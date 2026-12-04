<?php

namespace app\services;

require_once __DIR__ . '/SqlSelectStructureService.php';
require_once __DIR__ . '/ExploratorySqlAnalysisService.php';

class LiteralValueValidatorService
{
    public function validate(string $sql, array $tables = []): array
    {
        if (trim($sql) === '' || $tables === []) return [];
        try {
            $quotedNames = self::scanSql($sql);
            if ($quotedNames === false) return [];
            $tokens = SqlSelectStructureService::tokenizeForAnalysis($sql);
            if ($tokens === []) return [];
            $quotedIndex = 0;
            foreach ($tokens as &$token) {
                if (!empty($token['quoted'])) $token['exact'] = $quotedNames[$quotedIndex++];
            }
            unset($token);
            $analysis = ExploratorySqlAnalysisService::analyze($sql);
            $scopes = self::scopeTokens($tokens);
            $pending = [];
            foreach (($analysis['sourceAliases'] ?? []) as $binding) {
                if (($binding['kind'] ?? '') === 'cte') $pending[] = $binding['source'];
            }
            $reachable = [];
            while ($pending !== []) {
                $name = array_pop($pending);
                if (isset($reachable[$name]) || !isset($analysis['ctes'][$name])) continue;
                $reachable[$name] = true;
                foreach (($analysis['ctes'][$name]['dependencies'] ?? []) as $dependency) $pending[] = $dependency;
            }
            $records = $seen = [];
            self::checkScope($scopes['final'], $analysis, $tables, $records, $seen);
            foreach (array_keys($reachable) as $name) {
                if (isset($scopes['ctes'][$name], $analysis['ctes'][$name])) {
                    self::checkScope($scopes['ctes'][$name], $analysis['ctes'][$name], $tables, $records, $seen);
                }
            }
            return $records;
        } catch (\Throwable $exception) {
            return [];
        }
    }

    private static function checkScope(array $tokens, array $scope, array $tables, array &$records, array &$seen): void
    {
        $occurrences = self::sourceAliases($tokens);
        $quotedColumns = self::quotedColumns($tokens);
        $bindings = [];
        foreach (($scope['sourceAliases'] ?? []) as $alias => $binding) {
            if (($binding['kind'] ?? '') !== 'table' || ($occurrences[$alias]['count'] ?? 0) !== 1
                || !empty($occurrences[$alias]['invalid'])) continue;
            $table = self::physicalTable((string)($binding['source'] ?? ''), $tables);
            if ($table !== null) $bindings[$alias] = $table;
        }
        $expressions = [];
        if (is_string($scope['predicates']['where'] ?? null)) $expressions[] = $scope['predicates']['where'];
        foreach (($scope['joins'] ?? []) as $join) {
            if (is_string($join['predicate'] ?? null)) $expressions[] = $join['predicate'];
        }
        foreach ($expressions as $expression) {
            $tokens = SqlSelectStructureService::tokenizeForAnalysis($expression);
            foreach (self::booleanAtoms($tokens) as $atom) {
                foreach (self::literalComparisons($atom, $quotedColumns) as $comparison) {
                    $alias = $comparison['alias'];
                    $column = $comparison['column'];
                    if (!isset($bindings[$alias])) continue;
                    $table = $bindings[$alias];
                    $pattern = $tables[$table] ?? [];
                    if (($pattern['sampleComplete'][$column] ?? null) !== true
                        || !self::stringList($pattern['sampleValues'][$column] ?? null)) continue;
                    $values = $pattern['sampleValues'][$column];
                    foreach ($comparison['literals'] as $literal) {
                        if (in_array($literal, $values, true)) continue;
                        $key = json_encode([$table, $column, $literal]);
                        if (isset($seen[$key])) continue;
                        $seen[$key] = true;
                        $records[] = ['table' => $table, 'column' => $column, 'literal' => $literal,
                            'sampledValues' => array_slice($values, 0, 26), 'sampledCount' => count($values)];
                    }
                }
            }
        }
    }

    private static function quotedColumns(array $tokens): array
    {
        $columns = [];
        for ($i = 0; $i + 2 < count($tokens); $i++) {
            if (($tokens[$i]['kind'] ?? '') !== 'identifier' || ($tokens[$i + 1]['value'] ?? '') !== '.'
                || empty($tokens[$i + 2]['quoted'])) continue;
            $key = $tokens[$i]['value'] . '.' . $tokens[$i + 2]['value'];
            $columns[$key][$tokens[$i + 2]['exact']] = true;
        }
        return $columns;
    }

    private static function scanSql(string $sql)
    {
        $names = [];
        for ($i = 0, $length = strlen($sql); $i < $length;) {
            if (substr($sql, $i, 2) === '--') {
                $end = strpos($sql, "\n", $i + 2);
                $i = $end === false ? $length : $end + 1;
            } elseif (substr($sql, $i, 2) === '/*') {
                $end = strpos($sql, '*/', $i + 2);
                $nested = strpos($sql, '/*', $i + 2);
                if ($end === false || ($nested !== false && $nested < $end)) return false;
                $i = $end + 2;
            } elseif ($sql[$i] === "'") {
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === "'" && $i + 1 < $length && $sql[$i + 1] === "'") $i += 2;
                    elseif ($sql[$i++] === "'") break;
                }
            } elseif ($sql[$i] === '"') {
                $name = '';
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === '"' && $i + 1 < $length && $sql[$i + 1] === '"') { $name .= '"'; $i += 2; }
                    elseif ($sql[$i] === '"') { $i++; break; }
                    else $name .= $sql[$i++];
                }
                $names[] = $name;
            } elseif ($sql[$i] === '$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $match, 0, $i) === 1) {
                return false;
            } else $i++;
        }
        return $names;
    }

    private static function scopeTokens(array $tokens): array
    {
        if (($tokens[count($tokens) - 1]['value'] ?? '') === ';') array_pop($tokens);
        $result = ['ctes' => [], 'final' => $tokens];
        if (!self::keyword($tokens[0] ?? [], 'WITH')) return $result;
        $i = self::keyword($tokens[1] ?? [], 'RECURSIVE') ? 2 : 1;
        while (isset($tokens[$i]) && ($tokens[$i]['depth'] ?? -1) === 0 && ($tokens[$i]['kind'] ?? '') === 'identifier') {
            $name = $tokens[$i++]['value'];
            if (self::keyword($tokens[$i] ?? [], 'AS')) $i++;
            if (($tokens[$i]['value'] ?? '') !== '(' || ($tokens[$i]['depth'] ?? -1) !== 0) break;
            $open = $i++;
            while (isset($tokens[$i]) && !(($tokens[$i]['value'] ?? '') === ')' && ($tokens[$i]['depth'] ?? -1) === 0)) $i++;
            if (!isset($tokens[$i])) break;
            $result['ctes'][$name] = array_slice($tokens, $open + 1, $i - $open - 1);
            $i++;
            if (($tokens[$i]['value'] ?? '') !== ',') { $result['final'] = array_slice($tokens, $i); return $result; }
            $i++;
        }
        $result['final'] = array_slice($tokens, $i);
        return $result;
    }

    private static function sourceAliases(array $tokens): array
    {
        $base = self::baseDepth($tokens);
        $aliases = [];
        $from = false;
        for ($i = 0; $i < count($tokens); $i++) {
            if (($tokens[$i]['depth'] ?? -1) !== $base) continue;
            if (self::keyword($tokens[$i], 'FROM')) { $from = true; $i = self::readSource($tokens, $i + 1, $base, $aliases) - 1; }
            elseif (self::keyword($tokens[$i], 'JOIN') || ($from && ($tokens[$i]['value'] ?? '') === ',')) $i = self::readSource($tokens, $i + 1, $base, $aliases) - 1;
            elseif (in_array(strtoupper($tokens[$i]['value'] ?? ''), ['WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'UNION'], true)) $from = false;
        }
        return $aliases;
    }

    private static function readSource(array $tokens, int $i, int $base, array &$aliases): int
    {
        while (self::keyword($tokens[$i] ?? [], 'ONLY') || self::keyword($tokens[$i] ?? [], 'LATERAL')) $i++;
        if (($tokens[$i]['value'] ?? '') === '(') {
            $depth = $base;
            do { $i++; if (($tokens[$i]['value'] ?? '') === '(') $depth++; elseif (($tokens[$i]['value'] ?? '') === ')') $depth--; }
            while (isset($tokens[$i]) && $depth > $base);
            if (self::keyword($tokens[$i] ?? [], 'AS')) $i++;
            if (($tokens[$i]['kind'] ?? '') === 'identifier') self::markAlias($aliases, $tokens[$i++]['value'], true);
            return $i;
        }
        if (($tokens[$i]['kind'] ?? '') !== 'identifier') return $i + 1;
        $parts = [$tokens[$i++]['value']];
        while (isset($tokens[$i + 1]) && ($tokens[$i]['value'] ?? '') === '.' && ($tokens[$i + 1]['kind'] ?? '') === 'identifier') {
            $parts[] = $tokens[$i + 1]['value']; $i += 2;
        }
        $alias = end($parts);
        if (self::keyword($tokens[$i] ?? [], 'AS')) $i++;
        if (($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i]['depth'] ?? -1) === $base
            && !in_array(strtoupper($tokens[$i]['value']), ['ON', 'USING', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', 'NATURAL', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT'], true)) $alias = $tokens[$i++]['value'];
        $list = ($tokens[$i]['value'] ?? '') === '(' && ($tokens[$i]['depth'] ?? -1) === $base;
        self::markAlias($aliases, (string)$alias, $list);
        if ($list) { $i++; while (isset($tokens[$i]) && !(($tokens[$i]['value'] ?? '') === ')' && ($tokens[$i]['depth'] ?? -1) === $base)) $i++; $i++; }
        return $i;
    }

    private static function markAlias(array &$aliases, string $alias, bool $invalid): void
    {
        if (!isset($aliases[$alias])) $aliases[$alias] = ['count' => 0, 'invalid' => false];
        $aliases[$alias]['count']++;
        $aliases[$alias]['invalid'] = $aliases[$alias]['invalid'] || $invalid;
    }

    private static function booleanAtoms(array $tokens): array
    {
        if ($tokens === []) return [];
        $base = self::baseDepth($tokens);
        if (($tokens[0]['value'] ?? '') === '(' && self::wrapsExpression($tokens)) return self::booleanAtoms(array_slice($tokens, 1, -1));
        $case = $between = 0;
        $ands = [];
        foreach ($tokens as $i => $token) {
            if (($token['depth'] ?? -1) !== $base || ($token['kind'] ?? '') !== 'identifier' || !empty($token['quoted'])) continue;
            $word = strtoupper($token['value']);
            if ($word === 'CASE') { $case++; continue; }
            if ($word === 'END' && $case) { $case--; continue; }
            if ($case) continue;
            if ($word === 'OR') return [];
            if ($word === 'BETWEEN') $between++;
            elseif ($word === 'AND') { if ($between) $between--; else $ands[] = $i; }
        }
        if ($ands === []) return self::literalComparisons($tokens) === [] ? [] : [$tokens];
        $atoms = [];
        $start = 0;
        foreach ($ands as $i) { $atoms = array_merge($atoms, self::booleanAtoms(array_slice($tokens, $start, $i - $start))); $start = $i + 1; }
        return array_merge($atoms, self::booleanAtoms(array_slice($tokens, $start)));
    }

    private static function wrapsExpression(array $tokens): bool
    {
        $base = self::baseDepth($tokens);
        foreach ($tokens as $i => $token) if ($i > 0 && $i < count($tokens) - 1 && ($token['value'] ?? '') === ')' && ($token['depth'] ?? -1) === $base) return false;
        return end($tokens)['value'] === ')';
    }

    private static function literalComparisons(array $tokens, array $quotedColumns = []): array
    {
        $base = self::baseDepth($tokens);
        if (count($tokens) === 5 && ($tokens[3]['value'] ?? '') === '=' && ($tokens[4]['kind'] ?? '') === 'string') {
            $column = self::columnReference($tokens, 0, $base, $quotedColumns);
            return $column === null ? [] : [['alias' => $column[0], 'column' => $column[1], 'literals' => [self::decodeString($tokens[4]['value'])]]];
        }
        if (count($tokens) === 5 && ($tokens[0]['kind'] ?? '') === 'string' && ($tokens[1]['value'] ?? '') === '=') {
            $column = self::columnReference($tokens, 2, $base, $quotedColumns);
            return $column === null ? [] : [['alias' => $column[0], 'column' => $column[1], 'literals' => [self::decodeString($tokens[0]['value'])]]];
        }
        if (count($tokens) < 7 || !self::keyword($tokens[3] ?? [], 'IN') || ($tokens[4]['value'] ?? '') !== '(' || end($tokens)['value'] !== ')') return [];
        $column = self::columnReference($tokens, 0, $base, $quotedColumns);
        if ($column === null) return [];
        $literals = [];
        for ($i = 5; $i < count($tokens) - 1; $i++) {
            if (($i - 5) % 2 === 0) { if (($tokens[$i]['kind'] ?? '') !== 'string') return []; $literals[] = self::decodeString($tokens[$i]['value']); }
            elseif (($tokens[$i]['value'] ?? '') !== ',') return [];
        }
        return $literals === [] ? [] : [['alias' => $column[0], 'column' => $column[1], 'literals' => $literals]];
    }

    private static function columnReference(array $tokens, int $i, int $base, array $quotedColumns): ?array
    {
        if (($tokens[$i]['kind'] ?? '') !== 'identifier' || ($tokens[$i + 1]['value'] ?? '') !== '.'
            || ($tokens[$i + 2]['kind'] ?? '') !== 'identifier' || ($tokens[$i]['depth'] ?? -1) !== $base
            || ($tokens[$i + 2]['depth'] ?? -1) !== $base) return null;
        $alias = $tokens[$i]['value'];
        $column = $tokens[$i + 2]['value'];
        $quoted = $quotedColumns[$alias . '.' . $column] ?? [];
        if (count($quoted) > 1) return null;
        if ($quoted !== []) $column = (string)key($quoted);
        return [$alias, $column];
    }

    private static function decodeString(string $value): string { return str_replace("''", "'", substr($value, 1, -1)); }

    private static function stringList($values): bool
    {
        if (!is_array($values) || $values === []) return false;
        $i = 0;
        foreach ($values as $key => $value) if ($key !== $i++ || !is_string($value)) return false;
        return true;
    }

    private static function physicalTable(string $source, array $tables): ?string
    {
        if (strpos($source, '.') !== false) return isset($tables[$source]) ? $source : null;
        $matches = [];
        foreach ($tables as $table => $pattern) { $parts = explode('.', (string)$table); if (end($parts) === $source) $matches[] = (string)$table; }
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function baseDepth(array $tokens): int { $depths = array_column($tokens, 'depth'); return $depths === [] ? 0 : min($depths); }
    private static function keyword(array $token, string $word): bool
    {
        return ($token['kind'] ?? '') === 'identifier' && empty($token['quoted']) && strtoupper((string)($token['value'] ?? '')) === $word;
    }
}
