<?php

namespace app\services;

require_once __DIR__ . '/BuilderPathSearchCatalogService.php';

final class BuilderPathPriorityQueue extends \SplPriorityQueue
{
    public function compare($priority1, $priority2): int
    {
        return -BuilderPathSearchService::compareSearchOrder($priority1, $priority2);
    }
}

final class BuilderPathSearchService
{
    private const INTERMEDIATE_PENALTY = 100;

    public static function prepare(array $catalog): array
    {
        return BuilderPathSearchCatalogService::prepare($catalog);
    }

    public static function findShortestPath(array $prepared, array $sources, array $targets): ?array
    {
        $sources = array_values(array_unique(array_map('strval', $sources)));
        $targets = array_values(array_unique(array_map('strval', $targets)));
        $targetSet = array_fill_keys($targets, true);
        foreach ($sources as $source) {
            if (isset($targetSet[$source])) {
                return self::formatPath([], [$source]);
            }
        }

        $adjacency = $prepared['adjacency'];
        $sequence = 0;
        $queue = new BuilderPathPriorityQueue();
        $queue->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
        $best = [];
        foreach ($sources as $source) {
            if (!isset($adjacency[$source])) {
                continue;
            }
            $order = [0, [], $sequence++];
            $best[$source] = ['order' => $order, 'previous' => null];
            $queue->insert(['table' => $source, 'order' => $order], $order);
        }
        if ($queue->isEmpty()) {
            return null;
        }

        $settled = [];
        while (!$queue->isEmpty()) {
            $state = $queue->extract();
            $current = $state['table'];
            if (isset($settled[$current])
                || self::compareSearchOrder($state['order'], $best[$current]['order']) !== 0) {
                continue;
            }
            $settled[$current] = true;
            if (isset($targetSet[$current])) {
                return self::reconstructPath($best, $current);
            }

            if ($best[$current]['previous'] !== null
                && isset($prepared['policy_blocked_tables'][$current])) {
                continue;
            }

            foreach (($adjacency[$current] ?? []) as $edge) {
                $neighbour = $edge['neighbour'];
                if (isset($settled[$neighbour])) {
                    continue;
                }
                if (isset($prepared['policy_blocked_tables'][$neighbour])
                    && !isset($targetSet[$neighbour])) {
                    continue;
                }

                $sequence++;
                $tie = array_merge(
                    $state['order'][1],
                    [$prepared['relationship_ranks'][$edge['relationship']['relationship_id']]]
                );
                $cost = self::routeCost(
                    $state['order'][0],
                    $current,
                    $best[$current]['previous'] !== null,
                    $prepared['penalty_tables']
                );
                $order = [$cost, $tie, $sequence];
                if (isset($best[$neighbour])
                    && self::compareSearchOrder($order, $best[$neighbour]['order']) >= 0) {
                    continue;
                }

                $best[$neighbour] = [
                    'order' => $order,
                    'previous' => $current,
                    'relationship' => $edge['relationship'],
                ];
                $queue->insert(['table' => $neighbour, 'order' => $order], $order);
            }
        }

        return null;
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

        $prepared = self::prepare($catalog);
        if (!isset($prepared['adjacency'][$from]) || !isset($prepared['adjacency'][$to])) {
            return [];
        }

        $records = [];
        self::enumeratePaths(
            $prepared,
            $from,
            $to,
            $maxDepth,
            [],
            [$from],
            [$from => true],
            $records
        );
        usort($records, function (array $left, array $right): int {
            return self::compareSearchOrder($left['order'], $right['order']);
        });

        return array_map(function (array $record): array {
            return $record['path'];
        }, $records);
    }

    public static function chooseDefaultRelationshipId(array $catalog, string $pairId): ?string
    {
        return BuilderPathSearchCatalogService::chooseDefaultRelationshipId($catalog, $pairId);
    }

    public static function isLookupTableName(string $table): bool
    {
        return BuilderPathSearchCatalogService::isLookupTableName($table);
    }

    public static function lookupTablesForCatalog(array $catalog): array
    {
        return BuilderPathSearchCatalogService::lookupTablesForCatalog($catalog);
    }

    public static function eventTablesForCatalog(array $catalog): array
    {
        return BuilderPathSearchCatalogService::eventTablesForCatalog($catalog);
    }

    public static function routePenaltyTablesForCatalog(array $catalog): array
    {
        return BuilderPathSearchCatalogService::routePenaltyTablesForCatalog($catalog);
    }

    public static function policyBlockedTablesForCatalog(array $catalog): array
    {
        return BuilderPathSearchCatalogService::policyBlockedTablesForCatalog($catalog);
    }

    public static function isPolicyBlockedTable(string $table): bool
    {
        return BuilderPathSearchCatalogService::isPolicyBlockedTable($table);
    }

    public static function compareSearchOrder(array $left, array $right): int
    {
        if ($left[0] !== $right[0]) {
            return $left[0] < $right[0] ? -1 : 1;
        }
        $rankCount = min(count($left[1]), count($right[1]));
        for ($index = 0; $index < $rankCount; $index++) {
            if ($left[1][$index] !== $right[1][$index]) {
                return $left[1][$index] < $right[1][$index] ? -1 : 1;
            }
        }
        if (count($left[1]) !== count($right[1])) {
            return count($left[1]) < count($right[1]) ? -1 : 1;
        }
        if ($left[2] !== $right[2]) {
            return $left[2] < $right[2] ? -1 : 1;
        }
        return 0;
    }

    private static function routeCost(
        int $cost,
        string $table,
        bool $isIntermediate,
        array $penaltyTables
    ): int
    {
        $cost++;
        if ($isIntermediate && isset($penaltyTables[$table])) {
            $cost += self::INTERMEDIATE_PENALTY;
        }
        return $cost;
    }

    private static function pathCost(array $chain, array $penaltyTables): int
    {
        $cost = 0;
        for ($index = 0; $index < count($chain) - 1; $index++) {
            $cost = self::routeCost($cost, $chain[$index], $index > 0, $penaltyTables);
        }
        return $cost;
    }

    private static function reconstructPath(array $best, string $target): array
    {
        $chain = [$target];
        $relationships = [];
        $current = $target;
        while ($best[$current]['previous'] !== null) {
            $relationships[] = $best[$current]['relationship'];
            $current = $best[$current]['previous'];
            array_unshift($chain, $current);
        }
        return self::formatPath(array_reverse($relationships), $chain);
    }

    private static function enumeratePaths(
        array $prepared,
        string $current,
        string $target,
        int $maxDepth,
        array $relationships,
        array $chain,
        array $visited,
        array &$records
    ): void {
        if (count($relationships) >= $maxDepth
            || (count($chain) > 1 && isset($prepared['policy_blocked_tables'][$current]))) {
            return;
        }

        foreach (($prepared['adjacency'][$current] ?? []) as $edge) {
            $neighbour = $edge['neighbour'];
            if (isset($visited[$neighbour])) {
                continue;
            }
            if (isset($prepared['policy_blocked_tables'][$neighbour]) && $neighbour !== $target) {
                continue;
            }

            $newRelationships = array_merge($relationships, [$edge['relationship']]);
            $newChain = array_merge($chain, [$neighbour]);
            if ($neighbour === $target) {
                $path = self::formatPath($newRelationships, $newChain);
                $records[] = [
                    'path' => $path,
                    'order' => [
                        self::pathCost($newChain, $prepared['penalty_tables']),
                        self::relationshipTieRanks($newRelationships, $prepared['relationship_ranks']),
                        count($records),
                    ],
                ];
                continue;
            }
            $newVisited = $visited;
            $newVisited[$neighbour] = true;
            self::enumeratePaths(
                $prepared,
                $neighbour,
                $target,
                $maxDepth,
                $newRelationships,
                $newChain,
                $newVisited,
                $records
            );
        }
    }

    private static function relationshipTieRanks(array $relationships, array $ranks): array
    {
        $result = [];
        foreach ($relationships as $relationship) {
            $result[] = $ranks[$relationship['relationship_id']];
        }
        return $result;
    }

    private static function formatPath(array $relationships, array $chain): array
    {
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
}
