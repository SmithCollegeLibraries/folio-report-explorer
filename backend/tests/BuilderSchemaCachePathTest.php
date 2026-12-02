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
require_once __DIR__ . '/../services/BuilderSchemaService.php';

use app\services\BuilderRelationshipCatalogService;
use app\services\BuilderSchemaService;
use app\services\FolioSchemaService;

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
$catalog['subtable_parents'] = [];
foreach ($subtables as $subtable => $info) {
    $parent = $info['parent'] ?? null;
    if (is_string($parent) && $parent !== '') {
        $catalog['subtable_parents'][$subtable] = $parent;
    }
}
$physicalMapping = $mapping;
foreach ($subtables as $subtable => $_info) {
    $physicalMapping[$subtable] = $subtable;
}

setCachePathStatic(FolioSchemaService::class, 'schema', $schema);
setCachePathStatic(FolioSchemaService::class, 'discoveredMap', $physicalMapping);
setCachePathStatic(FolioSchemaService::class, 'discoveredColumns', $columns);
setCachePathStatic(FolioSchemaService::class, 'discoveredSubtables', $subtables);
setCachePathStatic(BuilderSchemaService::class, 'catalog', $catalog);

$expectedChains = [
    ['inventory.instance__t', 'inventory.item__t', [
        'inventory.instance__t', 'inventory.holdings_record__t', 'inventory.item__t',
    ]],
    ['inventory.instance__t', 'inventory.loan_type__t', [
        'inventory.instance__t', 'inventory.holdings_record__t', 'inventory.item__t', 'inventory.loan_type__t',
    ]],
    ['inventory.instance__t', 'inventory.material_type__t', [
        'inventory.instance__t', 'inventory.holdings_record__t', 'inventory.item__t', 'inventory.material_type__t',
    ]],
    ['inventory.holdings_record__t', 'inventory.item__t', [
        'inventory.holdings_record__t', 'inventory.item__t',
    ]],
    ['inventory.holdings_record__t', 'inventory.instance__t', [
        'inventory.holdings_record__t', 'inventory.instance__t',
    ]],
    ['circulation.loan__t', 'inventory.holdings_record__t', [
        'circulation.loan__t', 'inventory.item__t', 'inventory.holdings_record__t',
    ]],
];
foreach ($expectedChains as $assertion) {
    list($from, $to, $expectedChain) = $assertion;
    $path = BuilderSchemaService::findShortestPath($from, $to);
    expectCachePath(
        ($path['chain'] ?? null) === $expectedChain,
        'Unexpected cache route for ' . $from . ' to ' . $to . ': '
            . implode(' → ', $path['chain'] ?? [])
    );
}

$fundTransactionPath = BuilderSchemaService::findShortestPath(
    'finance.fund__t',
    'finance.transaction__t'
);
expectCachePath(
    ($fundTransactionPath['joins'][0]['relationship_id'] ?? null)
        === 'finance.transaction__t.to_fund_id->finance.fund__t.id',
    'Fund-to-transaction must use the default to_fund_id edge on committed caches.'
);

fwrite(STDOUT, "Builder committed-cache path test passed\n");
