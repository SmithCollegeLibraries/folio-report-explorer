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
require_once __DIR__ . '/../services/BuilderQueryDefinitionNormalizerService.php';

use app\services\BuilderRelationshipCatalogService;
use app\services\BuilderSchemaService;
use app\services\BuilderQueryDefinitionNormalizerService;
use app\services\FolioSchemaService;

function expectRouteCost($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function setRouteCostStatic(string $className, string $propertyName, $value): void
{
    $property = new ReflectionProperty($className, $propertyName);
    if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
    }
    $property->setValue(null, $value);
}

function emptyRouteCostCatalog(): array
{
    return [
        'relationships_by_id' => [],
        'defaults_by_pair' => [],
        'subtable_parents' => [],
    ];
}

function addRouteCostRelationship(
    array &$catalog,
    string $fromTable,
    string $fromColumn,
    string $toTable,
    string $toColumn = 'id',
    bool $default = true
): string {
    $relationshipId = BuilderRelationshipCatalogService::relationshipId(
        $fromTable,
        $fromColumn,
        $toTable,
        $toColumn
    );
    $pairId = BuilderRelationshipCatalogService::pairId($fromTable, $toTable);
    $catalog['relationships_by_id'][$relationshipId] = [
        'relationship_id' => $relationshipId,
        'pair_id' => $pairId,
        'from_table' => $fromTable,
        'from_column' => $fromColumn,
        'to_table' => $toTable,
        'to_column' => $toColumn,
        'label' => 'Synthetic relationship',
        'is_default' => $default,
        'source' => 'overlay',
    ];
    if ($default) {
        $catalog['defaults_by_pair'][$pairId] = $relationshipId;
    }
    return $relationshipId;
}

function installRouteCostCatalog(array $catalog): void
{
    $mapping = [];
    foreach (($catalog['relationships_by_id'] ?? []) as $relationship) {
        $mapping[$relationship['from_table']] = $relationship['from_table'];
        $mapping[$relationship['to_table']] = $relationship['to_table'];
    }
    foreach (($catalog['subtable_parents'] ?? []) as $subtable => $_parent) {
        $mapping[$subtable] = $subtable;
    }
    setRouteCostStatic(FolioSchemaService::class, 'schema', ['tables' => [], 'relationships' => []]);
    setRouteCostStatic(FolioSchemaService::class, 'discoveredMap', $mapping);
    setRouteCostStatic(BuilderSchemaService::class, 'catalog', $catalog);
}

function shortestRoute(array $catalog, string $from, string $to): ?array
{
    return BuilderSchemaService::findShortestPathInCatalog($catalog, $from, [$to]);
}

function testRouteCost(string $from, string $to, array $catalog, array $expectedChain, string $message): array
{
    $path = shortestRoute($catalog, $from, $to);
    expectRouteCost(($path['chain'] ?? null) === $expectedChain, $message);
    return $path;
}

$eventTables = [
    'circulation.loan__t',
    'circulation.request__t',
    'circulation.check_in__t',
    'orders.pieces__t',
    'finance.transaction__t',
];
$opaqueLookupSubtable = 'fixture.opaque_lookup_details__t';
$nestedLookupSubtable = 'fixture.opaque_nested_lookup_details__t';
$opaqueEventSubtable = 'fixture.opaque_event_details__t';
$nestedEventSubtable = 'fixture.opaque_nested_event_details__t';
$metadataCatalog = emptyRouteCostCatalog();
$metadataCatalog['subtable_parents'] = [
    $opaqueLookupSubtable => 'inventory.location__t',
    $nestedLookupSubtable => $opaqueLookupSubtable,
    $opaqueEventSubtable => 'circulation.request__t',
    $nestedEventSubtable => $opaqueEventSubtable,
];
foreach ([
    ['fixture.source__t', 'inventory.location__t'],
    ['fixture.source__t', 'inventory.synthetic_status__t'],
    ['fixture.source__t', 'users.groups__t'],
    ['fixture.source__t', $opaqueLookupSubtable],
    ['fixture.source__t', $nestedLookupSubtable],
    ['fixture.source__t', 'circulation.request__t'],
    ['fixture.source__t', $opaqueEventSubtable],
    ['fixture.source__t', $nestedEventSubtable],
] as $index => $pair) {
    addRouteCostRelationship($metadataCatalog, $pair[0], 'fk_' . $index, $pair[1]);
}
$lookupConstant = (new ReflectionClass(BuilderSchemaService::class))
    ->getReflectionConstant('LOOKUP_TABLES')->getValue();
expectRouteCost(
    $lookupConstant === [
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
    ],
    'The lookup constant must contain only the explicit line-4-prime tables.'
);
$penaltyTables = BuilderSchemaService::routePenaltyTablesForCatalog($metadataCatalog);
expectRouteCost(
    isset($penaltyTables['inventory.location__t'], $penaltyTables['inventory.synthetic_status__t'],
        $penaltyTables['users.groups__t'], $penaltyTables[$opaqueLookupSubtable],
        $penaltyTables[$nestedLookupSubtable], $penaltyTables['circulation.request__t'],
        $penaltyTables[$opaqueEventSubtable], $penaltyTables[$nestedEventSubtable]),
    'Explicit, patterned, users-schema, event, and metadata-derived subtable penalties must be included.'
);

$lookupRouteCatalog = emptyRouteCostCatalog();
$source = 'fixture.lookup_source__t';
$lookup = 'inventory.location__t';
$target = 'fixture.lookup_target__t';
$entityOne = 'fixture.lookup_entity_one__t';
$entityTwo = 'fixture.lookup_entity_two__t';
addRouteCostRelationship($lookupRouteCatalog, $source, 'location_id', $lookup);
addRouteCostRelationship($lookupRouteCatalog, $lookup, 'target_id', $target);
addRouteCostRelationship($lookupRouteCatalog, $source, 'entity_one_id', $entityOne);
addRouteCostRelationship($lookupRouteCatalog, $entityOne, 'entity_two_id', $entityTwo);
addRouteCostRelationship($lookupRouteCatalog, $entityTwo, 'target_id', $target);
$lookupEntityPath = testRouteCost(
    $source,
    $target,
    $lookupRouteCatalog,
    [$source, $entityOne, $entityTwo, $target],
    'A three-join entity route must beat a two-join route through location.'
);
$allLookupPaths = BuilderSchemaService::findAllPathsInCatalog($lookupRouteCatalog, $source, $target, 4);
expectRouteCost(
    count($allLookupPaths) === 2
        && $allLookupPaths[0]['chain'] === $lookupEntityPath['chain']
        && $allLookupPaths[1]['chain'] === [$source, $lookup, $target],
    'All-path search must sort by route cost and keep the lookup route available.'
);

$lookupOnlyCatalog = emptyRouteCostCatalog();
addRouteCostRelationship($lookupOnlyCatalog, $source, 'location_id', $lookup);
addRouteCostRelationship($lookupOnlyCatalog, $lookup, 'target_id', $target);
$lookupOnlyPath = testRouteCost(
    $source,
    $target,
    $lookupOnlyCatalog,
    [$source, $lookup, $target],
    'A lookup intermediate must remain usable when it is the only route.'
);

$eventAlternativePaths = [];
foreach ($eventTables as $index => $eventTable) {
    $origin = 'fixture.event_origin_' . $index . '__t';
    $safeOne = 'fixture.event_entity_one_' . $index . '__t';
    $safeTwo = 'fixture.event_entity_two_' . $index . '__t';
    $eventTarget = 'fixture.event_target_' . $index . '__t';
    $eventCatalog = emptyRouteCostCatalog();
    addRouteCostRelationship($eventCatalog, $origin, 'event_id', $eventTable);
    addRouteCostRelationship($eventCatalog, $eventTable, 'target_id', $eventTarget);
    addRouteCostRelationship($eventCatalog, $origin, 'entity_one_id', $safeOne);
    addRouteCostRelationship($eventCatalog, $safeOne, 'entity_two_id', $safeTwo);
    addRouteCostRelationship($eventCatalog, $safeTwo, 'target_id', $eventTarget);
    $eventSafePath = testRouteCost(
        $origin,
        $eventTarget,
        $eventCatalog,
        [$origin, $safeOne, $safeTwo, $eventTarget],
        $eventTable . ' must lose as an intermediate to the longer entity route.'
    );
    $eventPaths = BuilderSchemaService::findAllPathsInCatalog($eventCatalog, $origin, $eventTarget, 4);
    expectRouteCost(
        count($eventPaths) === 2 && $eventPaths[0]['chain'] === $eventSafePath['chain'],
        $eventTable . ' route costs must be sorted first in all-path search.'
    );
    $eventAlternativePaths[] = [$eventTable, $origin, $eventTarget];
}

$onlyEventCatalog = emptyRouteCostCatalog();
addRouteCostRelationship($onlyEventCatalog, $source, 'event_id', 'circulation.request__t');
addRouteCostRelationship($onlyEventCatalog, 'circulation.request__t', 'target_id', $target);
$onlyEventPath = testRouteCost(
    $source,
    $target,
    $onlyEventCatalog,
    [$source, 'circulation.request__t', $target],
    'An event intermediate must remain usable when it is the only route.'
);

$endpointCatalog = emptyRouteCostCatalog();
$endpointSource = 'inventory.location__t';
$endpointEvent = 'circulation.request__t';
$endpointTarget = 'fixture.endpoint_target__t';
$endpointEntity = 'fixture.endpoint_entity__t';
addRouteCostRelationship($endpointCatalog, $endpointSource, 'direct_id', $endpointTarget);
addRouteCostRelationship($endpointCatalog, $endpointSource, 'entity_id', $endpointEntity);
addRouteCostRelationship($endpointCatalog, $endpointEntity, 'target_id', $endpointTarget);
$endpointTargetPath = testRouteCost(
    $endpointSource,
    $endpointTarget,
    $endpointCatalog,
    [$endpointSource, $endpointTarget],
    'A lookup endpoint must not receive the intermediate penalty.'
);
$eventTargetCatalog = emptyRouteCostCatalog();
addRouteCostRelationship($eventTargetCatalog, $source, 'direct_id', $endpointEvent);
addRouteCostRelationship($eventTargetCatalog, $source, 'entity_id', $endpointEntity);
addRouteCostRelationship($eventTargetCatalog, $endpointEntity, 'event_id', $endpointEvent);
$eventTargetPath = testRouteCost(
    $source,
    $endpointEvent,
    $eventTargetCatalog,
    [$source, $endpointEvent],
    'An event endpoint must not receive the intermediate penalty.'
);
$endpointStartCatalog = emptyRouteCostCatalog();
addRouteCostRelationship($endpointStartCatalog, $endpointSource, 'direct_id', $target);
$endpointStartPath = testRouteCost(
    $endpointSource,
    $target,
    $endpointStartCatalog,
    [$endpointSource, $target],
    'A lookup table must remain valid as the route start.'
);

$tieCatalog = emptyRouteCostCatalog();
$tieSource = 'fixture.tie_source__t';
$tieMiddle = 'fixture.tie_middle__t';
$tieTarget = 'fixture.tie_target__t';
$nonDefaultId = addRouteCostRelationship($tieCatalog, $tieSource, 'a_relation_id', $tieMiddle, 'id', false);
$defaultId = addRouteCostRelationship($tieCatalog, $tieSource, 'z_relation_id', $tieMiddle, 'id', true);
addRouteCostRelationship($tieCatalog, $tieMiddle, 'target_id', $tieTarget);
$tieDefaultPath = testRouteCost(
    $tieSource,
    $tieTarget,
    $tieCatalog,
    [$tieSource, $tieMiddle, $tieTarget],
    'The default relationship must win an equal-cost route tie.'
);
expectRouteCost(
    ($tieDefaultPath['joins'][0]['relationship_id'] ?? null) === $defaultId
        && $defaultId !== $nonDefaultId,
    'Default relationship ordering must precede relationship ID ordering.'
);
$idTieCatalog = emptyRouteCostCatalog();
$idTieSource = 'fixture.id_tie_source__t';
$alpha = 'fixture.alpha_branch__t';
$zeta = 'fixture.zeta_branch__t';
$idTieTarget = 'fixture.id_tie_target__t';
$alphaId = addRouteCostRelationship($idTieCatalog, $idTieSource, 'a_branch_id', $alpha);
addRouteCostRelationship($idTieCatalog, $idTieSource, 'z_branch_id', $zeta);
addRouteCostRelationship($idTieCatalog, $alpha, 'target_id', $idTieTarget);
addRouteCostRelationship($idTieCatalog, $zeta, 'target_id', $idTieTarget);
$idTiePath = testRouteCost(
    $idTieSource,
    $idTieTarget,
    $idTieCatalog,
    [$idTieSource, $alpha, $idTieTarget],
    'Relationship ID ordering must break equal-cost, equal-default route ties.'
);
expectRouteCost(
    ($idTiePath['joins'][0]['relationship_id'] ?? null) === $alphaId,
    'The lexically first relationship ID must retain the current tie order.'
);
$idTiePaths = BuilderSchemaService::findAllPathsInCatalog($idTieCatalog, $idTieSource, $idTieTarget, 3);
expectRouteCost(
    ($idTiePaths[0]['joins'][0]['relationship_id'] ?? null) === $alphaId,
    'All-path search must preserve the same tie order after route-cost sorting.'
);

$pathCostMethod = new ReflectionMethod(BuilderSchemaService::class, 'pathCost');
if (PHP_VERSION_ID < 80100) {
    $pathCostMethod->setAccessible(true);
}
$endpointPenaltyTables = BuilderSchemaService::routePenaltyTablesForCatalog($endpointCatalog);
$endpointEventPenaltyTables = BuilderSchemaService::routePenaltyTablesForCatalog($eventTargetCatalog);
expectRouteCost(
    $pathCostMethod->invoke(null, [$endpointSource, $endpointTarget], $endpointPenaltyTables) === 1
        && $pathCostMethod->invoke(null, [$endpointSource, $endpointEntity, $endpointTarget], $endpointPenaltyTables) === 2
        && $pathCostMethod->invoke(null, [$source, 'circulation.request__t'], $endpointEventPenaltyTables) === 1,
    'Path endpoints must not receive the lookup or event intermediate penalty.'
);

$normalizerCatalog = emptyRouteCostCatalog();
$instance = 'inventory.instance__t';
$holdings = 'inventory.holdings_record__t';
$item = 'inventory.item__t';
$request = 'circulation.request__t';
addRouteCostRelationship($normalizerCatalog, $instance, 'id', $holdings);
addRouteCostRelationship($normalizerCatalog, $holdings, 'id', $item);
addRouteCostRelationship($normalizerCatalog, $instance, 'instance_id', $request);
addRouteCostRelationship($normalizerCatalog, $request, 'item_id', $item);
$normalized = BuilderQueryDefinitionNormalizerService::normalizeWithCatalog(
    [
        'schemaIdentity' => 'ldlite',
        'tables' => [$instance, $item],
        'joins' => 'auto',
    ],
    [],
    $normalizerCatalog
);
expectRouteCost(
    count($normalized['joins']) === 2
        && in_array($holdings, $normalized['tables'], true)
        && !in_array($request, $normalized['tables'], true),
    'Normalizer automatic joins must use the shared cost search and prefer holdings to request.'
);

fwrite(STDOUT, "Builder route cost test passed\n");
