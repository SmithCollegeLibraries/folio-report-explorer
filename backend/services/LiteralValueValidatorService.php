<?php

namespace app\services;

require_once __DIR__ . '/SqlSelectStructureService.php';

class LiteralValueValidatorService
{
    private const WORD_ROLES = [
        'AS' => 'modifier', 'CROSS' => 'join_modifier', 'EXCEPT' => 'clause', 'FETCH' => 'clause', 'FOR' => 'clause', 'FULL' => 'join_modifier',
        'FROM' => 'from', 'GROUP' => 'clause', 'HAVING' => 'clause', 'INNER' => 'join_modifier', 'INTERSECT' => 'clause', 'JOIN' => 'join',
        'LATERAL' => 'modifier', 'LEFT' => 'join_modifier', 'LIMIT' => 'clause', 'MATERIALIZED' => 'modifier', 'NATURAL' => 'join_modifier', 'OFFSET' => 'clause',
        'ON' => 'modifier', 'ONLY' => 'modifier', 'ORDER' => 'clause', 'OUTER' => 'modifier', 'RECURSIVE' => 'modifier', 'RIGHT' => 'join_modifier',
        'SELECT' => 'select', 'UNION' => 'clause', 'USING' => 'modifier', 'WHERE' => 'clause', 'WINDOW' => 'clause', 'WITH' => 'modifier',
    ];
    public function validate(string $sql, array $tables = []): array
    {
        if (trim($sql) === '' || $tables === [] || !self::ordinaryStringsOnly($sql)) return [];
        try {
            $tokens = SqlSelectStructureService::tokenizeForAnalysis($sql);
            if ($tokens === [] || !self::balanced($tokens)) return [];
            if (($tokens[count($tokens) - 1]['value'] ?? '') === ';') array_pop($tokens);
            foreach ($tokens as $token) if (($token['value'] ?? '') === ';') return [];
            $parsed = self::scopes($tokens);
            if ($parsed === false) return [];
            $reachable = [];
            $pending = [];
            foreach (self::sources($parsed['final']['tokens'], array_keys($parsed['ctes'])) as $source) {
                if ($source['kind'] === 'cte') $pending[] = $source['source'];
            }
            while ($pending !== []) {
                $name = array_pop($pending);
                if (isset($reachable[$name]) || !isset($parsed['ctes'][$name])) continue;
                $reachable[$name] = true;
                foreach ($parsed['ctes'][$name]['dependencies'] as $dependency) $pending[] = $dependency;
            }
            $records = $seen = [];
            self::checkScope($parsed['final'], array_keys($parsed['ctes']), $tables, $records, $seen);
            foreach (array_keys($reachable) as $name) {
                self::checkScope($parsed['ctes'][$name], $parsed['ctes'][$name]['visible'], $tables, $records, $seen);
            }
            return $records;
        } catch (\Throwable $exception) {
            return [];
        }
    }

    private static function ordinaryStringsOnly(string $sql): bool
    {
        $length = strlen($sql);
        for ($i = 0; $i < $length;) {
            $char = $sql[$i];
            if ($char === '"' || $char === '$' || $char === '[' || substr($sql, $i, 2) === '--' || substr($sql, $i, 2) === '/*') return false;
            if ($char !== "'") { $i++; continue; }
            if ($i > 0 && ($sql[$i - 1] === 'e' || $sql[$i - 1] === 'E')
                && ($i < 2 || preg_match('/[A-Za-z0-9_]/', $sql[$i - 2]) !== 1)) return false;
            if ($i > 1 && $sql[$i - 1] === '&' && ($sql[$i - 2] === 'u' || $sql[$i - 2] === 'U')
                && ($i < 3 || preg_match('/[A-Za-z0-9_]/', $sql[$i - 3]) !== 1)) return false;
            $i++;
            $closed = false;
            while ($i < $length) {
                if ($sql[$i] === "'" && $i + 1 < $length && $sql[$i + 1] === "'") $i += 2;
                elseif ($sql[$i++] === "'") { $closed = true; break; }
            }
            if (!$closed) return false;
        }
        return true;
    }

    private static function balanced(array $tokens): bool
    {
        $depth = 0;
        foreach ($tokens as $token) if (($token['kind'] ?? '') === 'symbol') {
            if ($token['value'] === '(') $depth++;
            elseif ($token['value'] === ')' && --$depth < 0) return false;
        }
        return $depth === 0;
    }

    private static function scopes(array $tokens)
    {
        $result = ['ctes' => [], 'final' => ['tokens' => $tokens, 'depth' => 0]];
        if (!self::wordAt($tokens, 0, 'WITH')) return $result;
        if (self::wordAt($tokens, 1, 'RECURSIVE')) return false;
        $i = 1;
        while (isset($tokens[$i]) && ($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i]['depth'] ?? -1) === 0) {
            $name = $tokens[$i++]['value'];
            if (isset($result['ctes'][$name]) || self::symbolAt($tokens, $i, '(', 0)) return false;
            if (!self::wordAt($tokens, $i++, 'AS')) return false;
            if (self::wordAt($tokens, $i, 'NOT') || self::wordAt($tokens, $i, 'MATERIALIZED')) return false;
            if (!self::symbolAt($tokens, $i, '(', 0)) return false;
            $open = $i++;
            while (isset($tokens[$i]) && !self::symbolAt($tokens, $i, ')', 0)) $i++;
            if (!isset($tokens[$i])) return false;
            $body = array_slice($tokens, $open + 1, $i - $open - 1); $visible = array_keys($result['ctes']);
            $dependencies = [];
            foreach (self::sources($body, $visible) as $source) if ($source['kind'] === 'cte') $dependencies[$source['source']] = true;
            $result['ctes'][$name] = ['tokens' => $body, 'depth' => ($tokens[$open]['depth'] ?? 0) + 1,
                'visible' => $visible, 'dependencies' => array_keys($dependencies)];
            $i++;
            if (!isset($tokens[$i])) return false;
            if (!self::symbolAt($tokens, $i, ',', 0)) { $result['final'] = ['tokens' => array_slice($tokens, $i), 'depth' => 0]; return $result; }
            $i++;
        }
        return false;
    }

    private static function sources(array $tokens, array $ctes, array $aliases = []): array
    {
        $selects = $from = [];
        $sources = [];
        foreach ($tokens as $i => $token) {
            $depth = $token['depth'] ?? 0;
            if (self::wordAt($tokens, $i, 'SELECT')) { $selects[$depth] = true; $from[$depth] = false; continue; }
            if (self::wordAt($tokens, $i, 'FROM')) {
                if (empty($selects[$depth]) || self::wordAt($tokens, $i - 1, 'DISTINCT')) continue;
                $from[$depth] = true;
                $sources[] = self::readSource($tokens, $i + 1, $depth, $ctes, $aliases); continue;
            }
            if (self::wordAt($tokens, $i, 'JOIN') && !empty($selects[$depth])) $sources[] = self::readSource($tokens, $i + 1, $depth, $ctes, $aliases);
            elseif (self::symbolAt($tokens, $i, ',', $depth) && !empty($from[$depth])) $sources[] = self::readSource($tokens, $i + 1, $depth, $ctes, $aliases);
            elseif (self::wordRoleAt($tokens, $i) === 'clause') $from[$depth] = false;
        }
        return $sources;
    }

    private static function readSource(array $tokens, int $i, int $depth, array $ctes, array $aliases): array
    {
        while (self::wordAt($tokens, $i, 'ONLY') || self::wordAt($tokens, $i, 'LATERAL')) $i++;
        if (self::symbolAt($tokens, $i, '(', $depth)) {
            $i = self::afterParentheses($tokens, $i, $depth);
            if (self::wordAt($tokens, $i, 'AS')) $i++;
            $alias = ($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i]['depth'] ?? -1) === $depth && in_array($tokens[$i]['value'], $aliases, true) ? $tokens[$i]['value'] : null;
            return ['depth' => $depth, 'source' => '', 'alias' => $alias, 'kind' => 'derived', 'invalid' => true];
        }
        if (($tokens[$i]['kind'] ?? '') !== 'identifier') return ['depth' => $depth, 'source' => '', 'alias' => null, 'kind' => 'derived', 'invalid' => true];
        $parts = [$tokens[$i++]['value']];
        while (self::symbolAt($tokens, $i, '.', $depth) && ($tokens[$i + 1]['kind'] ?? '') === 'identifier') {
            $parts[] = $tokens[$i + 1]['value']; $i += 2;
        }
        $source = implode('.', $parts);
        if (self::symbolAt($tokens, $i, '(', $depth)) {
            $i = self::afterParentheses($tokens, $i, $depth);
            if (self::wordAt($tokens, $i, 'AS')) $i++;
            $alias = ($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i]['depth'] ?? -1) === $depth && in_array($tokens[$i]['value'], $aliases, true) ? $tokens[$i]['value'] : null;
            return ['depth' => $depth, 'source' => $source, 'alias' => $alias, 'kind' => 'derived', 'invalid' => true];
        }
        $alias = end($parts);
        if (self::wordAt($tokens, $i, 'AS')) {
            $i++;
            if (($tokens[$i]['kind'] ?? '') !== 'identifier') return ['depth' => $depth, 'source' => $source, 'alias' => $alias, 'kind' => 'table', 'invalid' => true];
            $alias = $tokens[$i]['value']; $i++;
        } elseif (($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i]['depth'] ?? -1) === $depth && in_array($tokens[$i]['value'], $aliases, true)) { $alias = $tokens[$i]['value']; $i++; }
        $list = self::symbolAt($tokens, $i, '(', $depth);
        return ['depth' => $depth, 'source' => $source, 'alias' => $alias,
            'kind' => count($parts) === 1 && in_array($source, $ctes, true) ? 'cte' : 'table', 'invalid' => $list];
    }

    private static function afterParentheses(array $tokens, int $i, int $depth): int { $i++; while (isset($tokens[$i]) && !self::symbolAt($tokens, $i, ')', $depth)) $i++; return isset($tokens[$i]) ? $i + 1 : count($tokens); }
    private static function aliasCandidates(array $tokens, int $depth): array { $aliases = []; foreach ($tokens as $i => $token) if (($token['depth'] ?? -1) === $depth && ($token['kind'] ?? '') === 'identifier' && self::symbolAt($tokens, $i + 1, '.', $depth) && ($tokens[$i + 2]['kind'] ?? '') === 'identifier' && ($tokens[$i + 2]['depth'] ?? -1) === $depth) $aliases[] = $token['value']; return array_values(array_unique($aliases)); }

    private static function checkScope(array $scope, array $ctes, array $tables, array &$records, array &$seen): void
    {
        $counts = $bindings = [];
        foreach (self::sources($scope['tokens'], $ctes, self::aliasCandidates($scope['tokens'], $scope['depth'])) as $source) if ($source['depth'] === $scope['depth'] && $source['alias'] !== null) {
            $alias = $source['alias']; $counts[$alias] = ($counts[$alias] ?? 0) + 1;
            if ($counts[$alias] === 1) $bindings[$alias] = $source;
        }
        foreach (self::predicates($scope['tokens'], $scope['depth']) as $expression) {
            foreach (self::booleanAtoms($expression, $scope['depth']) as $atom) {
                $comparison = self::parseAtom($atom, $scope['depth']);
                if ($comparison === null) continue;
                $alias = $comparison['alias'];
                if (($counts[$alias] ?? 0) !== 1 || !isset($bindings[$alias])
                    || $bindings[$alias]['kind'] !== 'table' || $bindings[$alias]['invalid']) continue;
                $table = self::physicalTable($bindings[$alias]['source'], $tables);
                if ($table === null) continue;
                $pattern = $tables[$table];
                $column = $comparison['column'];
                $values = $pattern['sampleValues'][$column] ?? null;
                if (($pattern['sampleComplete'][$column] ?? null) !== true || !self::stringList($values)) continue;
                foreach ($comparison['literals'] as $literal) {
                    if (in_array($literal, $values, true)) continue;
                    $key = serialize([$table, $column, $literal]);
                    if (isset($seen[$key])) continue;
                    $seen[$key] = true;
                    $records[] = ['table' => $table, 'column' => $column, 'literal' => $literal,
                        'sampledValues' => array_slice($values, 0, 26), 'sampledCount' => count($values)];
                }
            }
        }
    }

    private static function predicates(array $tokens, int $depth): array
    {
        $expressions = [];
        foreach ($tokens as $i => $token) if (($token['depth'] ?? -1) === $depth
            && (self::wordAt($tokens, $i, 'WHERE') || self::wordAt($tokens, $i, 'ON'))) {
            $on = self::wordAt($tokens, $i, 'ON'); $start = $end = $i + 1;
            while (isset($tokens[$end]) && !self::expressionBoundary($tokens, $end, $depth, $on)) $end++;
            $expression = array_slice($tokens, $start, $end - $start);
            if ($expression !== []) $expressions[] = ['tokens' => $expression, 'depth' => $depth];
        }
        return $expressions;
    }

    private static function expressionBoundary(array $tokens, int $i, int $depth, bool $on): bool
    {
        if (($tokens[$i]['depth'] ?? -1) < $depth && self::symbolAt($tokens, $i, ')', $tokens[$i]['depth'] ?? -1)) return true;
        if (($tokens[$i]['depth'] ?? -1) !== $depth) return false;
        if (self::symbolAt($tokens, $i, ';', $depth) || ($on && self::symbolAt($tokens, $i, ',', $depth))) return true;
        $role = self::wordRoleAt($tokens, $i);
        if ($role === 'clause') return true;
        if (!$on) return false;
        if ($role === 'join') return true;
        if ($role !== 'join_modifier') return false;
        $next = $i + 1;
        if (self::wordAt($tokens, $next, 'OUTER')) $next++;
        return self::wordRoleAt($tokens, $next) === 'join' && ($tokens[$next]['depth'] ?? -1) === $depth;
    }

    private static function booleanAtoms(array $expression, int $depth): array
    {
        $tokens = $expression['tokens'];
        $last = count($tokens) - 1;
        if ($tokens === [] || (($tokens[$last]['depth'] ?? -1) === $depth
            && (self::wordAt($tokens, $last, 'AND') || self::wordAt($tokens, $last, 'OR')))) return [];
        $wrapped = self::symbolAt($tokens, 0, '(', $depth) && self::symbolAt($tokens, $last, ')', $depth);
        for ($i = 1; $wrapped && $i < $last; $i++) if (self::symbolAt($tokens, $i, ')', $depth)) $wrapped = false;
        if ($wrapped) return self::booleanAtoms(['tokens' => array_slice($tokens, 1, -1)], $depth + 1);
        $case = $between = 0;
        $ands = [];
        foreach ($tokens as $i => $token) {
            if (($token['depth'] ?? -1) !== $depth) continue;
            if (self::wordAt($tokens, $i, 'CASE')) { $case++; continue; }
            if (self::wordAt($tokens, $i, 'END') && $case > 0) { $case--; continue; }
            if ($case > 0) continue;
            if (self::wordAt($tokens, $i, 'OR')) return [];
            if (self::wordAt($tokens, $i, 'BETWEEN')) $between++;
            elseif (self::wordAt($tokens, $i, 'AND')) { if ($between > 0) $between--; else $ands[] = $i; }
        }
        if ($ands === []) return [$tokens];
        $atoms = [];
        $start = 0;
        foreach ($ands as $i) {
            $atoms = array_merge($atoms, self::booleanAtoms(['tokens' => array_slice($tokens, $start, $i - $start)], $depth));
            $start = $i + 1;
        }
        return array_merge($atoms, self::booleanAtoms(['tokens' => array_slice($tokens, $start)], $depth));
    }

    private static function parseAtom(array $tokens, int $depth): ?array
    {
        if (count($tokens) === 5 && self::symbolAt($tokens, 3, '=', $depth) && ($tokens[4]['kind'] ?? '') === 'string') {
            $column = self::columnAt($tokens, 0, $depth);
            return $column === null ? null : ['alias' => $column[0], 'column' => $column[1], 'literals' => [self::decode($tokens[4]['value'])]];
        }
        if (count($tokens) === 5 && ($tokens[0]['kind'] ?? '') === 'string' && self::symbolAt($tokens, 1, '=', $depth)) {
            $column = self::columnAt($tokens, 2, $depth);
            return $column === null ? null : ['alias' => $column[0], 'column' => $column[1], 'literals' => [self::decode($tokens[0]['value'])]];
        }
        if (count($tokens) < 7 || !self::wordAt($tokens, 3, 'IN') || !self::symbolAt($tokens, 4, '(', $depth)
            || !self::symbolAt($tokens, count($tokens) - 1, ')', $depth)) return null;
        $column = self::columnAt($tokens, 0, $depth);
        if ($column === null) return null;
        $literals = [];
        $expectString = true;
        for ($i = 5; $i < count($tokens) - 1; $i++) {
            if ($expectString && ($tokens[$i]['kind'] ?? '') === 'string' && ($tokens[$i]['depth'] ?? -1) === $depth + 1) {
                $literals[] = self::decode($tokens[$i]['value']); $expectString = false;
            } elseif (!$expectString && self::symbolAt($tokens, $i, ',', $depth + 1)) $expectString = true;
            else return null;
        }
        return $literals !== [] && !$expectString ? ['alias' => $column[0], 'column' => $column[1], 'literals' => $literals] : null;
    }

    private static function columnAt(array $tokens, int $i, int $depth): ?array
    {
        if (($tokens[$i]['kind'] ?? '') !== 'identifier' || !self::symbolAt($tokens, $i + 1, '.', $depth)
            || ($tokens[$i + 2]['kind'] ?? '') !== 'identifier' || ($tokens[$i]['depth'] ?? -1) !== $depth
            || ($tokens[$i + 2]['depth'] ?? -1) !== $depth) return null;
        return [$tokens[$i]['value'], $tokens[$i + 2]['value']];
    }

    private static function decode(string $literal): string { return str_replace("''", "'", substr($literal, 1, -1)); }

    private static function stringList($values): bool { if (!is_array($values) || $values === []) return false; $i = 0; foreach ($values as $key => $value) if ($key !== $i++ || !is_string($value)) return false; return true; }

    private static function physicalTable(string $source, array $tables): ?string
    {
        if (strpos($source, '.') !== false) return isset($tables[$source]) ? $source : null;
        $matches = [];
        foreach ($tables as $table => $pattern) { $parts = explode('.', (string)$table); if (end($parts) === $source) $matches[] = (string)$table; }
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function wordAt(array $tokens, int $i, string $word): bool { return $i >= 0 && ($tokens[$i]['kind'] ?? '') === 'identifier' && ($tokens[$i - 1]['value'] ?? '') !== '.' && strtoupper((string)($tokens[$i]['value'] ?? '')) === $word; }
    private static function wordRoleAt(array $tokens, int $i): ?string { return $i < 0 || ($tokens[$i]['kind'] ?? '') !== 'identifier' || ($tokens[$i - 1]['value'] ?? '') === '.' ? null : (self::WORD_ROLES[strtoupper((string)$tokens[$i]['value'])] ?? null); }
    private static function symbolAt(array $tokens, int $i, string $symbol, int $depth): bool { return $i >= 0 && ($tokens[$i]['kind'] ?? '') === 'symbol' && ($tokens[$i]['value'] ?? '') === $symbol && ($tokens[$i]['depth'] ?? -1) === $depth; }
}
