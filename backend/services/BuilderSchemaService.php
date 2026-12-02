<?php

namespace app\services;

require_once __DIR__ . '/BuilderRelationshipCatalogService.php';
require_once __DIR__ . '/FolioSchemaService.php';

final class BuilderSchemaService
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

    /** @var array|null Request-local canonical relationship catalog. */
    private static $catalog = null;

    public static function getTables(?array $filter = null): array
    {
        $legacyTables = FolioSchemaService::getTables();
        foreach ($legacyTables as $legacyName => $summary) {
            $physicalName = (string)($summary['sql_name'] ?? $legacyName);
            $isLocal = ($summary['domain'] ?? null) === 'local' || ($summary['source'] ?? null) === 'local';
            if (!$isLocal && strpos($physicalName, '.') === false && $physicalName === $legacyName) {
                \Yii::warning(
                    'Omitting unverified Builder table mapping for ' . $legacyName . '.',
                    'builder.schema'
                );
            }
        }

        if ($filter !== null) {
            $mapping = FolioSchemaService::getBuilderSchemaInputs()['mapping'];
            $filter = array_values(array_unique(array_map(function (string $name) use ($mapping): string {
                return (string)($mapping[$name] ?? $name);
            }, $filter)));
        }

        return self::projectTables($legacyTables, $filter);
    }

    public static function getTable(string $physicalName): ?array
    {
        $resolvedPhysicalName = self::physicalNameFor($physicalName);
        if ($resolvedPhysicalName === null) {
            return null;
        }

        $legacyName = self::legacyNameFor($resolvedPhysicalName) ?? $resolvedPhysicalName;
        $legacyDetail = FolioSchemaService::getTable($legacyName);
        if ($legacyDetail === null) {
            return null;
        }

        return self::projectTable($legacyDetail, self::catalog());
    }

    public static function findShortestPath(string $from, string $to): ?array
    {
        $from = self::physicalNameFor($from);
        $to = self::physicalNameFor($to);
        if ($from === null || $to === null) {
            return null;
        }
        if ($from === $to) {
            return self::formatPath([], $from);
        }

        return self::findShortestPathInCatalog(self::catalog(), $from, [$to]);
    }

    public static function findShortestPathInCatalog(array $catalog, string $from, array $targets): ?array
    {
        $targetSet = array_fill_keys(array_values(array_unique($targets)), true);
        if (isset($targetSet[$from])) {
            return self::formatPath([], $from);
        }

        $adjacency = self::buildAdjacency($catalog);
        if (!isset($adjacency[$from])) {
            return null;
        }
        $routePenaltyTables = self::routePenaltyTablesForCatalog($catalog);
        $relationshipRanks = self::relationshipRanks($catalog);
        $queue = new \SplPriorityQueue();
        $queue->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
        $sequence = 0;
        $queue->insert([
            'table' => $from,
            'relationships' => [],
            'chain' => [$from],
            'tie' => [],
            'cost' => 0,
        ], [0, [], 0]);
        $bestCosts = [$from => 0];
        $bestTies = [$from => []];
        $settled = [];

        while (!$queue->isEmpty()) {
            $state = $queue->extract();
            $current = $state['table'];
            if (isset($settled[$current])
                || $state['cost'] !== $bestCosts[$current]
                || $state['tie'] !== $bestTies[$current]) {
                continue;
            }
            $settled[$current] = true;
            if (isset($targetSet[$current])) {
                return self::formatPath($state['relationships'], $from, $state['chain']);
            }

            foreach (($adjacency[$current] ?? []) as $edge) {
                $neighbour = $edge['neighbour'];
                if (isset($settled[$neighbour])) {
                    continue;
                }
                $cost = $state['cost'] + 1;
                if (!isset($targetSet[$neighbour]) && isset($routePenaltyTables[$neighbour])) {
                    $cost += 100;
                }
                $relationshipId = $edge['relationship']['relationship_id'];
                $tie = array_merge($state['tie'], [$relationshipRanks[$relationshipId]]);
                if (isset($bestCosts[$neighbour])
                    && ($cost > $bestCosts[$neighbour]
                        || ($cost === $bestCosts[$neighbour]
                            && self::compareRouteTies($tie, $bestTies[$neighbour]) >= 0))) {
                    continue;
                }

                $bestCosts[$neighbour] = $cost;
                $bestTies[$neighbour] = $tie;
                $sequence++;
                $priorityTie = array_map(function (int $rank): int {
                    return -$rank;
                }, $tie);
                $queue->insert([
                    'table' => $neighbour,
                    'relationships' => array_merge($state['relationships'], [$edge['relationship']]),
                    'chain' => array_merge($state['chain'], [$neighbour]),
                    'tie' => $tie,
                    'cost' => $cost,
                ], [-$cost, $priorityTie, -$sequence]);
            }
        }

        return null;
    }

    public static function findAllPaths(string $from, string $to, int $maxDepth = 6): array
    {
        $from = self::physicalNameFor($from);
        $to = self::physicalNameFor($to);
        if ($from === null || $to === null) {
            return [];
        }

        return self::findAllPathsInCatalog(self::catalog(), $from, $to, $maxDepth);
    }

    public static function findAllPathsInCatalog(
        array $catalog,
        string $from,
        string $to,
        int $maxDepth = 6
    ): array {
        if ($from === $to || $maxDepth < 1) {
            return [];
        }

        $adjacency = self::buildAdjacency($catalog);
        if (!isset($adjacency[$from]) || !isset($adjacency[$to])) {
            return [];
        }

        $paths = [];
        $routePenaltyTables = self::routePenaltyTablesForCatalog($catalog);
        self::findPaths(
            $adjacency,
            $from,
            $to,
            $maxDepth,
            [],
            [$from],
            [$from => true],
            $paths
        );

        usort($paths, function (array $left, array $right) use ($routePenaltyTables): int {
            $leftCost = self::pathCost($left['chain'], $routePenaltyTables);
            $rightCost = self::pathCost($right['chain'], $routePenaltyTables);
            if ($leftCost !== $rightCost) {
                return $leftCost < $rightCost ? -1 : 1;
            }
            $joinCount = min(count($left['joins']), count($right['joins']));
            for ($index = 0; $index < $joinCount; $index++) {
                $leftJoin = $left['joins'][$index];
                $rightJoin = $right['joins'][$index];
                if ($leftJoin['is_default'] !== $rightJoin['is_default']) {
                    return $leftJoin['is_default'] ? -1 : 1;
                }
                $comparison = strcmp($leftJoin['relationship_id'], $rightJoin['relationship_id']);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }
            return count($left['joins']) <=> count($right['joins']);
        });

        return $paths;
    }

    public static function getRelationship(string $relationshipId): ?array
    {
        $catalog = self::catalog();
        return $catalog['relationships_by_id'][$relationshipId] ?? null;
    }

    public static function chooseDefaultRelationshipId(array $catalog, string $pairId): ?string
    {
        if (isset($catalog['defaults_by_pair'][$pairId])) {
            return (string)$catalog['defaults_by_pair'][$pairId];
        }

        $candidateIds = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            if (($relationship['pair_id'] ?? null) !== $pairId) {
                continue;
            }
            if (!empty($relationship['is_default'])) {
                return (string)$relationship['relationship_id'];
            }
            $candidateIds[] = (string)$relationship['relationship_id'];
        }
        sort($candidateIds, SORT_STRING);
        return $candidateIds[0] ?? null;
    }

    public static function eventTablesForCatalog(array $catalog): array
    {
        return self::expandSubtables(array_fill_keys(self::EVENT_TABLES, true), $catalog);
    }

    public static function routePenaltyTablesForCatalog(array $catalog): array
    {
        return self::lookupTablesForCatalog($catalog) + self::eventTablesForCatalog($catalog);
    }

    public static function lookupTablesForCatalog(array $catalog): array
    {
        $lookupTables = array_fill_keys(self::LOOKUP_TABLES, true);
        $tables = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            $tables[$relationship['from_table']] = true;
            $tables[$relationship['to_table']] = true;
        }
        foreach (array_keys($tables) as $table) {
            if (strpos($table, 'users.') === 0
                || preg_match('/_(type|status|policy)__t$/', $table) === 1) {
                $lookupTables[$table] = true;
            }
        }

        return self::expandSubtables($lookupTables, $catalog);
    }

    private static function expandSubtables(array $tables, array $catalog): array
    {
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (($catalog['subtable_parents'] ?? []) as $subtable => $parent) {
                if (is_string($parent) && isset($tables[$parent]) && !isset($tables[$subtable])) {
                    $tables[$subtable] = true;
                    $changed = true;
                }
            }
        }

        return $tables;
    }

    private static function pathCost(array $chain, array $routePenaltyTables): int
    {
        $cost = max(0, count($chain) - 1);
        foreach (array_slice($chain, 1, -1) as $table) {
            if (isset($routePenaltyTables[$table])) {
                $cost += 100;
            }
        }
        return $cost;
    }

    private static function relationshipRanks(array $catalog): array
    {
        $relationships = array_values($catalog['relationships_by_id'] ?? []);
        foreach ($relationships as &$relationship) {
            $relationship['is_default'] = $relationship['relationship_id']
                === self::chooseDefaultRelationshipId($catalog, $relationship['pair_id']);
        }
        unset($relationship);
        usort($relationships, function (array $left, array $right): int {
            if ($left['is_default'] !== $right['is_default']) {
                return $left['is_default'] ? -1 : 1;
            }
            return strcmp($left['relationship_id'], $right['relationship_id']);
        });
        $ranks = [];
        foreach ($relationships as $rank => $relationship) {
            $ranks[$relationship['relationship_id']] = $rank;
        }
        return $ranks;
    }

    private static function compareRouteTies(array $left, array $right): int
    {
        $commonLength = min(count($left), count($right));
        for ($index = 0; $index < $commonLength; $index++) {
            if ($left[$index] !== $right[$index]) {
                return $left[$index] < $right[$index] ? -1 : 1;
            }
        }
        return count($left) <=> count($right);
    }

    public static function legacyNameFor(string $physicalName): ?string
    {
        $mapping = self::physicalToLegacyMap();
        return $mapping[$physicalName] ?? null;
    }

    public static function physicalNameFor(string $input): ?string
    {
        $inputs = FolioSchemaService::getBuilderSchemaInputs();
        $mapping = $inputs['mapping'];
        if (isset($mapping[$input])) {
            return (string)$mapping[$input];
        }
        if (in_array($input, $mapping, true)) {
            return $input;
        }

        $tables = self::projectTables(FolioSchemaService::getTables(), [$input]);
        return isset($tables[$input]) ? $input : null;
    }

    public static function physicalToLegacyMap(): array
    {
        $inputs = FolioSchemaService::getBuilderSchemaInputs();
        $mapping = $inputs['mapping'];
        ksort($mapping, SORT_STRING);
        $result = [];
        foreach ($mapping as $legacyName => $physicalName) {
            if (!isset($result[$physicalName]) || $legacyName !== $physicalName) {
                $result[$physicalName] = $legacyName;
            }
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    public static function catalog(): array
    {
        if (self::$catalog !== null) {
            return self::$catalog;
        }

        $inputs = FolioSchemaService::getBuilderSchemaInputs();
        $overlay = BuilderRelationshipCatalogService::loadOverlay(
            \Yii::$app->params['builderRelationshipOverlayPath']
        );
        self::$catalog = BuilderRelationshipCatalogService::buildWithSubtables(
            $inputs['legacy_relationships'],
            $inputs['mapping'],
            $inputs['columns_by_physical_table'],
            $inputs['subtables'],
            $overlay
        );
        self::$catalog['subtable_parents'] = [];
        foreach (($inputs['subtables'] ?? []) as $subtable => $info) {
            $parent = $info['parent'] ?? null;
            if (is_string($parent) && $parent !== '') {
                self::$catalog['subtable_parents'][$subtable] = $parent;
            }
        }
        foreach ((self::$catalog['warnings'] ?? []) as $warning) {
            \Yii::warning($warning, 'builder.relationship_catalog');
        }

        return self::$catalog;
    }

    public static function projectTables(array $legacyTables, ?array $filter): array
    {
        $result = [];
        foreach ($legacyTables as $legacyName => $summary) {
            $physicalName = (string)($summary['sql_name'] ?? $legacyName);
            $isLocal = ($summary['domain'] ?? null) === 'local' || ($summary['source'] ?? null) === 'local';
            $isPhysical = strpos($physicalName, '.') !== false;
            $isMapped = $physicalName !== $legacyName;
            if (!$isLocal && !$isPhysical && !$isMapped) {
                continue;
            }
            if ($filter !== null && !in_array($physicalName, $filter, true)) {
                continue;
            }
            $summary['name'] = $physicalName;
            $summary['sql_name'] = $physicalName;
            $summary['alias_name'] = $physicalName === $legacyName ? null : $legacyName;
            $result[$physicalName] = $summary;
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    public static function projectTable(array $legacyDetail, array $catalog): array
    {
        $legacyName = (string)($legacyDetail['name'] ?? '');
        $physicalName = (string)($legacyDetail['sql_name'] ?? $legacyName);
        $aliasName = $physicalName === $legacyName
            ? ($legacyDetail['alias_name'] ?? null)
            : $legacyName;
        $legacyDetail['name'] = $physicalName;
        $legacyDetail['sql_name'] = $physicalName;
        $legacyDetail['alias_name'] = $aliasName;
        $legacyDetail['relationships'] = ['parents' => [], 'children' => []];

        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            if (($relationship['from_table'] ?? null) === $physicalName) {
                $legacyDetail['relationships']['parents'][] = self::projectParentRelationship($relationship);
            }
            if (($relationship['to_table'] ?? null) === $physicalName) {
                $legacyDetail['relationships']['children'][] = self::projectChildRelationship($relationship);
            }
        }

        foreach (['parents', 'children'] as $direction) {
            usort($legacyDetail['relationships'][$direction], function (array $left, array $right): int {
                if ($left['is_default'] !== $right['is_default']) {
                    return $left['is_default'] ? -1 : 1;
                }
                return strcmp($left['relationship_id'], $right['relationship_id']);
            });
        }

        return $legacyDetail;
    }

    private static function buildAdjacency(array $catalog): array
    {
        $adjacency = [];
        foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
            $from = $relationship['from_table'];
            $to = $relationship['to_table'];
            $defaultId = self::chooseDefaultRelationshipId($catalog, $relationship['pair_id']);
            $relationship['is_default'] = $relationship['relationship_id'] === $defaultId;
            $adjacency[$from][] = ['neighbour' => $to, 'relationship' => $relationship];
            $adjacency[$to][] = ['neighbour' => $from, 'relationship' => $relationship];
        }

        foreach ($adjacency as &$edges) {
            usort($edges, function (array $left, array $right): int {
                $leftRelationship = $left['relationship'];
                $rightRelationship = $right['relationship'];
                if ($leftRelationship['is_default'] !== $rightRelationship['is_default']) {
                    return $leftRelationship['is_default'] ? -1 : 1;
                }
                return strcmp($leftRelationship['relationship_id'], $rightRelationship['relationship_id']);
            });
        }
        unset($edges);

        return $adjacency;
    }

    private static function findPaths(
        array $adjacency,
        string $current,
        string $target,
        int $maxDepth,
        array $relationships,
        array $chain,
        array $visited,
        array &$paths
    ): void {
        if (count($relationships) >= $maxDepth) {
            return;
        }

        foreach (($adjacency[$current] ?? []) as $edge) {
            $neighbour = $edge['neighbour'];
            if (isset($visited[$neighbour])) {
                continue;
            }

            $newRelationships = array_merge($relationships, [$edge['relationship']]);
            $newChain = array_merge($chain, [$neighbour]);
            if ($neighbour === $target) {
                $paths[] = self::formatPath($newRelationships, $chain[0], $newChain);
                continue;
            }
            $newVisited = $visited;
            $newVisited[$neighbour] = true;
            self::findPaths(
                $adjacency,
                $neighbour,
                $target,
                $maxDepth,
                $newRelationships,
                $newChain,
                $newVisited,
                $paths
            );
        }
    }

    private static function formatPath(array $relationships, string $start, ?array $chain = null): array
    {
        $chain = $chain ?? [$start];
        $joins = [];
        $sqlParts = [];
        foreach ($relationships as $index => $relationship) {
            $joins[] = array_merge($relationship, [
                'foreign_key' => $relationship['label'] ?? 'Reviewed relationship',
            ]);
            $joinedTable = $chain[$index + 1];
            $sqlParts[] = 'JOIN ' . $joinedTable
                . "\n  ON " . $relationship['to_table'] . '.' . $relationship['to_column']
                . ' = ' . $relationship['from_table'] . '.' . $relationship['from_column'];
        }

        return [
            'chain' => $chain,
            'hops' => count($relationships),
            'joins' => $joins,
            'sql_fragment' => implode("\n", $sqlParts),
        ];
    }

    private static function projectParentRelationship(array $relationship): array
    {
        return array_merge($relationship, [
            'parent_table' => $relationship['to_table'],
            'parent_column' => $relationship['to_column'],
            'local_column' => $relationship['from_column'],
            'foreign_key' => $relationship['label'],
        ]);
    }

    private static function projectChildRelationship(array $relationship): array
    {
        return array_merge($relationship, [
            'child_table' => $relationship['from_table'],
            'child_column' => $relationship['from_column'],
            'local_column' => $relationship['to_column'],
            'foreign_key' => $relationship['label'],
        ]);
    }
}
