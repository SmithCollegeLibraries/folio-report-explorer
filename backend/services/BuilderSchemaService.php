<?php

namespace app\services;

require_once __DIR__ . '/BuilderRelationshipCatalogService.php';
require_once __DIR__ . '/BuilderPathSearchService.php';
require_once __DIR__ . '/FolioSchemaService.php';

final class BuilderSchemaService
{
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
        return BuilderPathSearchService::findShortestPath(
            BuilderPathSearchService::prepare(self::catalog()),
            [$from],
            [$to]
        );
    }

    public static function findAllPaths(string $from, string $to, int $maxDepth = 6): array
    {
        $from = self::physicalNameFor($from);
        $to = self::physicalNameFor($to);
        if ($from === null || $to === null) {
            return [];
        }

        return BuilderPathSearchService::findAllPathsInCatalog(self::catalog(), $from, $to, $maxDepth);
    }

    public static function getRelationship(string $relationshipId): ?array
    {
        $catalog = self::catalog();
        return $catalog['relationships_by_id'][$relationshipId] ?? null;
    }

    public static function chooseDefaultRelationshipId(array $catalog, string $pairId): ?string
    {
        return BuilderPathSearchService::chooseDefaultRelationshipId($catalog, $pairId);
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
