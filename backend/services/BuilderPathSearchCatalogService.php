<?php

namespace app\services;

require_once __DIR__ . '/BuilderRelationshipCatalogService.php';
require_once __DIR__ . '/FolioSchemaService.php';

final class BuilderPathSearchCatalogService
{
    private const LOOKUP_TABLES = [
        'inventory.location__t',
        'inventory.loclibrary__t',
        'inventory.loccampus__t',
        'inventory.locinstitution__t',
        'inventory.service_point__t',
        'inventory.loan_type__t',
        'inventory.material_type__t',
        'inventory.call_number_type__t',
        'inventory.mode_of_issuance__t',
        'finance.fund_type__t',
        'finance.expense_class__t',
    ];

    private const EVENT_TABLES = [
        'circulation.loan__t',
        'circulation.request__t',
        'circulation.check_in__t',
        'orders.pieces__t',
        'finance.transaction__t',
    ];

    public static function prepare(array $catalog): array
    {
        $relationshipsByPair = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationshipId => $relationship) {
            if (!is_array($relationship)) {
                continue;
            }
            $relationship['relationship_id'] = (string)($relationship['relationship_id'] ?? $relationshipId);
            $relationship['pair_id'] = (string)($relationship['pair_id'] ?? BuilderRelationshipCatalogService::pairId(
                (string)$relationship['from_table'],
                (string)$relationship['to_table']
            ));
            $relationshipsByPair[$relationship['pair_id']][] = $relationship;
        }

        $defaultsByPair = [];
        foreach ($relationshipsByPair as $pairId => $relationships) {
            $requested = $catalog['defaults_by_pair'][$pairId] ?? null;
            foreach ($relationships as $relationship) {
                if ($relationship['relationship_id'] === $requested) {
                    $defaultsByPair[$pairId] = $requested;
                    break;
                }
            }
            if (isset($defaultsByPair[$pairId])) {
                continue;
            }

            usort($relationships, function (array $left, array $right): int {
                if (!empty($left['is_default']) !== !empty($right['is_default'])) {
                    return !empty($left['is_default']) ? -1 : 1;
                }
                return strcmp($left['relationship_id'], $right['relationship_id']);
            });
            $defaultsByPair[$pairId] = (string)$relationships[0]['relationship_id'];
        }

        $adjacency = [];
        $relationships = [];
        foreach ($relationshipsByPair as $pairId => $pairRelationships) {
            foreach ($pairRelationships as $relationship) {
                $relationship['is_default'] = $relationship['relationship_id'] === $defaultsByPair[$pairId];
                $relationships[$relationship['relationship_id']] = $relationship;
                $from = (string)$relationship['from_table'];
                $to = (string)$relationship['to_table'];
                $adjacency[$from][] = ['neighbour' => $to, 'relationship' => $relationship];
                $adjacency[$to][] = ['neighbour' => $from, 'relationship' => $relationship];
            }
        }

        $rankedRelationships = array_values($relationships);
        usort($rankedRelationships, function (array $left, array $right): int {
            if ($left['is_default'] !== $right['is_default']) {
                return $left['is_default'] ? -1 : 1;
            }
            return strcmp($left['relationship_id'], $right['relationship_id']);
        });
        $relationshipRanks = [];
        foreach ($rankedRelationships as $rank => $relationship) {
            $relationshipRanks[$relationship['relationship_id']] = $rank;
        }

        foreach ($adjacency as &$edges) {
            usort($edges, function (array $left, array $right) use ($relationshipRanks): int {
                return BuilderPathSearchService::compareSearchOrder(
                    [0, [$relationshipRanks[$left['relationship']['relationship_id']]], 0],
                    [0, [$relationshipRanks[$right['relationship']['relationship_id']]], 0]
                );
            });
        }
        unset($edges);

        $classifications = self::classifyTables($catalog);
        $penaltyTables = [];
        $policyBlockedTables = [];
        foreach (array_keys($adjacency) as $table) {
            if (!empty($classifications[$table]['lookup']) || !empty($classifications[$table]['event'])) {
                $penaltyTables[$table] = true;
            }
            if (self::isPolicyBlockedTable($table)) {
                $policyBlockedTables[$table] = true;
            }
        }

        return [
            'adjacency' => $adjacency,
            'relationship_ranks' => $relationshipRanks,
            'penalty_tables' => $penaltyTables,
            'policy_blocked_tables' => $policyBlockedTables,
        ];
    }

    public static function chooseDefaultRelationshipId(array $catalog, string $pairId): ?string
    {
        if (isset($catalog['defaults_by_pair'][$pairId])) {
            return (string)$catalog['defaults_by_pair'][$pairId];
        }
        $candidateIds = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationshipId => $relationship) {
            $relationshipPairId = (string)($relationship['pair_id'] ?? BuilderRelationshipCatalogService::pairId(
                (string)($relationship['from_table'] ?? ''),
                (string)($relationship['to_table'] ?? '')
            ));
            if ($relationshipPairId !== $pairId) {
                continue;
            }
            $id = (string)($relationship['relationship_id'] ?? $relationshipId);
            if (!empty($relationship['is_default'])) {
                return $id;
            }
            $candidateIds[] = $id;
        }
        sort($candidateIds, SORT_STRING);
        return $candidateIds[0] ?? null;
    }

    public static function isLookupTableName(string $table): bool
    {
        return in_array($table, self::LOOKUP_TABLES, true)
            || strpos($table, 'users.') === 0
            || preg_match('/_(type|status|policy)__t$/', $table) === 1;
    }

    public static function lookupTablesForCatalog(array $catalog): array
    {
        $tables = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            foreach (['from_table', 'to_table'] as $side) {
                $table = (string)($relationship[$side] ?? '');
                if ($table !== '' && self::isLookupTableName($table)) {
                    $tables[$table] = true;
                }
            }
        }
        foreach (self::classifyTables($catalog) as $table => $classification) {
            if (!empty($classification['lookup'])) {
                $tables[$table] = true;
            }
        }
        return $tables;
    }

    public static function eventTablesForCatalog(array $catalog): array
    {
        $tables = array_fill_keys(self::EVENT_TABLES, true);
        foreach (self::classifyTables($catalog) as $table => $classification) {
            if (!empty($classification['event'])) {
                $tables[$table] = true;
            }
        }
        return $tables;
    }

    public static function routePenaltyTablesForCatalog(array $catalog): array
    {
        return self::lookupTablesForCatalog($catalog) + self::eventTablesForCatalog($catalog);
    }

    public static function policyBlockedTablesForCatalog(array $catalog): array
    {
        $blocked = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            foreach (['from_table', 'to_table'] as $side) {
                $table = (string)($relationship[$side] ?? '');
                if ($table !== '' && self::isPolicyBlockedTable($table)) {
                    $blocked[$table] = true;
                }
            }
        }
        return $blocked;
    }

    public static function isPolicyBlockedTable(string $table): bool
    {
        $table = strtolower($table);
        foreach (FolioSchemaService::EXCLUDED_TABLES as $blockedTable) {
            $blockedTable = strtolower($blockedTable);
            if ($table === $blockedTable || strpos($table, $blockedTable . '__') === 0) {
                return true;
            }
        }
        if (strpos($table, '.') === false) {
            return false;
        }

        list($schema, $tableName) = explode('.', $table, 2);
        if (($schema === 'users' && $tableName !== 'groups__t') || $schema === 'perms') {
            return true;
        }
        if ($schema === 'marctab' && preg_match('/^mt[0-9]{3}$/i', $tableName) === 1) {
            return false;
        }
        return in_array($schema, array_map('strtolower', FolioSchemaService::EXCLUDED_SCHEMAS), true);
    }

    private static function classifyTables(array $catalog): array
    {
        $classifications = [];
        foreach (self::LOOKUP_TABLES as $table) {
            $classifications[$table]['lookup'] = true;
        }
        foreach (self::EVENT_TABLES as $table) {
            $classifications[$table]['event'] = true;
        }
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            foreach (['from_table', 'to_table'] as $side) {
                $table = (string)($relationship[$side] ?? '');
                if ($table !== '' && self::isLookupTableName($table)) {
                    $classifications[$table]['lookup'] = true;
                }
            }
        }

        $parents = $catalog['subtable_parents'] ?? [];
        foreach ($parents as $subtable => $parent) {
            $current = $parent;
            $ancestors = [];
            while (is_string($current) && $current !== '' && !isset($ancestors[$current])) {
                $ancestors[$current] = true;
                if (!empty($classifications[$current]['lookup'])) {
                    $classifications[$subtable]['lookup'] = true;
                }
                if (!empty($classifications[$current]['event'])) {
                    $classifications[$subtable]['event'] = true;
                }
                if (!isset($parents[$current])) {
                    break;
                }
                $current = $parents[$current];
            }
        }
        return $classifications;
    }
}
