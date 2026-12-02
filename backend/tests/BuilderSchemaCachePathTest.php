<?php

if (!class_exists('Yii')) {
    class Yii
    {
        public static $app;

        public static function warning($message, $category = null): void
        {
        }
    }
}

require_once __DIR__ . '/../services/BuilderRelationshipCatalogService.php';
require_once __DIR__ . '/../services/BuilderPathSearchService.php';
require_once __DIR__ . '/../services/BuilderSchemaService.php';
require_once __DIR__ . '/../services/BuilderQueryDefinitionNormalizerService.php';
require_once __DIR__ . '/../services/SqlBuilderService.php';

use app\services\BuilderPathSearchService;
use app\services\BuilderQueryDefinitionNormalizerService;
use app\services\BuilderRelationshipCatalogService;
use app\services\BuilderSchemaService;
use app\services\FolioSchemaService;
use app\services\SqlBuilderService;

function expectCachePath($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function readBuilderCache(string $name): array
{
    $path = __DIR__ . '/../data/' . $name;
    $decoded = json_decode(file_get_contents($path), true);
    if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Could not read committed cache ' . $name . '.');
    }
    return $decoded;
}

function setCachePathStatic(string $className, string $propertyName, $value): void
{
    $property = new ReflectionProperty($className, $propertyName);
    if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
    }
    $property->setValue(null, $value);
}

function buildNamedRouteFixture(): array
{
    $rows = [
        ['inventory.holdings_record__t', 'instance_id', 'inventory.instance__t', 'id', true],
        ['inventory.item__t', 'holdings_record_id', 'inventory.holdings_record__t', 'id', true],
        ['circulation.loan__t', 'item_id', 'inventory.item__t', 'id', true],
        ['circulation.loan__t', 'location_id', 'inventory.location__t', 'id', true],
        ['inventory.holdings_record__t', 'temporary_location_id', 'inventory.location__t', 'id', true],
        ['inventory.item__t', 'temporary_loan_type_id', 'inventory.loan_type__t', 'id', false],
        ['inventory.item__t', 'permanent_loan_type_id', 'inventory.loan_type__t', 'id', true],
        ['inventory.item__t', 'material_type_id', 'inventory.material_type__t', 'id', true],
        ['finance.transaction__t', 'from_fund_id', 'finance.fund__t', 'id', false],
        ['finance.transaction__t', 'to_fund_id', 'finance.fund__t', 'id', true],
    ];
    $columns = [];
    $overlay = [];
    foreach ($rows as $row) {
        list($from, $fromColumn, $to, $toColumn, $default) = $row;
        foreach ([[$from, $fromColumn], [$to, $toColumn]] as $endpoint) {
            list($table, $column) = $endpoint;
            $columns[$table] = $columns[$table] ?? [];
            $columns[$table][] = ['name' => $column, 'type' => 'uuid'];
        }
        $overlay[] = [
            'fromTable' => $from,
            'fromColumn' => $fromColumn,
            'toTable' => $to,
            'toColumn' => $toColumn,
            'label' => 'Synthetic route',
            'default' => $default,
        ];
    }
    return BuilderRelationshipCatalogService::buildWithSubtables(
        [],
        [],
        $columns,
        [],
        ['version' => 1, 'relationships' => $overlay]
    );
}

function assertNamedRoutes(array $catalog, string $label): void
{
    $prepared = BuilderPathSearchService::prepare($catalog);
    $instance = 'inventory.instance__t';
    $holdings = 'inventory.holdings_record__t';
    $item = 'inventory.item__t';
    $loanType = 'inventory.loan_type__t';
    $materialType = 'inventory.material_type__t';
    $loan = 'circulation.loan__t';
    $fund = 'finance.fund__t';
    $transaction = 'finance.transaction__t';
    $routes = [
        [$instance, $item, [$instance, $holdings, $item], [
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
        ]],
        [$item, $instance, [$item, $holdings, $instance], [
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
        ]],
        [$instance, $loanType, [$instance, $holdings, $item, $loanType], [
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
            'inventory.item__t.permanent_loan_type_id->inventory.loan_type__t.id',
        ]],
        [$loanType, $instance, [$loanType, $item, $holdings, $instance], [
            'inventory.item__t.permanent_loan_type_id->inventory.loan_type__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
        ]],
        [$instance, $materialType, [$instance, $holdings, $item, $materialType], [
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
            'inventory.item__t.material_type_id->inventory.material_type__t.id',
        ]],
        [$materialType, $instance, [$materialType, $item, $holdings, $instance], [
            'inventory.item__t.material_type_id->inventory.material_type__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
        ]],
        [$holdings, $item, [$holdings, $item], [
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
        ]],
        [$holdings, $instance, [$holdings, $instance], [
            'inventory.holdings_record__t.instance_id->inventory.instance__t.id',
        ]],
        [$loan, $holdings, [$loan, $item, $holdings], [
            'circulation.loan__t.item_id->inventory.item__t.id',
            'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
        ]],
        [$fund, $transaction, [$fund, $transaction], [
            'finance.transaction__t.to_fund_id->finance.fund__t.id',
        ]],
        [$transaction, $fund, [$transaction, $fund], [
            'finance.transaction__t.to_fund_id->finance.fund__t.id',
        ]],
    ];

    foreach ($routes as $route) {
        list($from, $to, $expectedChain, $expectedIds) = $route;
        $path = BuilderPathSearchService::findShortestPath($prepared, [$from], [$to]);
        expectCachePath(
            ($path['chain'] ?? null) === $expectedChain
                && array_column($path['joins'] ?? [], 'relationship_id') === $expectedIds,
            $label . ' route mismatch for ' . $from . ' to ' . $to . ': '
                . implode(' → ', $path['chain'] ?? [])
        );
    }
}

$schema = readBuilderCache('folio_schema.json');
$mappingCache = readBuilderCache('table_mapping_cache.json');
$columnCache = readBuilderCache('column_cache.json');
$subtableCache = readBuilderCache('subtable_cache.json');
$overlay = BuilderRelationshipCatalogService::loadOverlay(
    __DIR__ . '/../data/builder_relationship_overrides.json'
);
$mapping = $mappingCache['mapping'];
$columns = $columnCache['columns'];
$subtables = $subtableCache['subtables'];
$catalog = BuilderRelationshipCatalogService::buildWithSubtables(
    $schema['relationships'] ?? [],
    $mapping,
    $columns,
    $subtables,
    $overlay
);

$physicalMapping = $mapping;
$physicalToLegacyMap = [];
foreach ($mapping as $legacy => $physical) {
    $physicalToLegacyMap[$physical] = $legacy;
}
foreach ($subtables as $subtable => $_info) {
    $physicalMapping[$subtable] = $subtable;
    $physicalToLegacyMap[$subtable] = $subtable;
}

Yii::$app = (object)['params' => ['defaultQueryLimit' => 100, 'maxQueryRows' => 1000]];
setCachePathStatic(FolioSchemaService::class, 'schema', $schema);
setCachePathStatic(FolioSchemaService::class, 'discoveredMap', $physicalMapping);
setCachePathStatic(FolioSchemaService::class, 'discoveredColumns', $columns);
setCachePathStatic(FolioSchemaService::class, 'discoveredSubtables', $subtables);
setCachePathStatic(BuilderSchemaService::class, 'catalog', $catalog);

$syntheticCatalog = buildNamedRouteFixture();
assertNamedRoutes($syntheticCatalog, 'Synthetic FOLIO-shaped fixture');
assertNamedRoutes($catalog, 'Committed schema caches');

$loanHoldingsPath = BuilderPathSearchService::findShortestPath(
    BuilderPathSearchService::prepare($syntheticCatalog),
    ['circulation.loan__t'],
    ['inventory.holdings_record__t']
);
expectCachePath(
    array_column($loanHoldingsPath['joins'] ?? [], 'relationship_id') === [
        'circulation.loan__t.item_id->inventory.item__t.id',
        'inventory.item__t.holdings_record_id->inventory.holdings_record__t.id',
    ],
    'Synthetic loan-to-holdings must choose item over the competing loan-to-location-to-holdings route.'
);

$definition = [
    'schemaIdentity' => 'ldlite',
    'tables' => ['inventory.service_point_user__t', 'orders.po_line__t'],
    'columns' => [
        ['table' => 'inventory.service_point_user__t', 'column' => 'id'],
        ['table' => 'orders.po_line__t', 'column' => 'id'],
    ],
    'joins' => 'auto',
    'limit' => 10,
];
$normalized = BuilderQueryDefinitionNormalizerService::normalizeWithCatalog(
    $definition,
    $physicalToLegacyMap,
    $catalog
);
$compiled = SqlBuilderService::build($normalized);
expectCachePath(
    strpos($compiled['sql'], 'users.users__t') === false,
    'The service-point-user to PO-line SQL must not include users.users__t.'
);
SqlBuilderService::validateSafety($compiled['sql']);
SqlBuilderService::validateTablePolicy($compiled['sql']);

fwrite(STDOUT, "Builder synthetic and committed-cache path tests passed\n");
