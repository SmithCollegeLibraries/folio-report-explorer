<?php

require_once __DIR__ . '/../services/BuilderRelationshipCatalogService.php';
require_once __DIR__ . '/../services/BuilderPathSearchService.php';
require_once __DIR__ . '/../services/BuilderQueryDefinitionNormalizerService.php';

use app\services\BuilderPathSearchService;
use app\services\BuilderPathSearchCatalogService;
use app\services\BuilderQueryDefinitionNormalizerService;
use app\services\BuilderRelationshipCatalogService;

function expectRouteCost($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

function emptyRouteCatalog(): array
{
    return ['relationships_by_id' => [], 'defaults_by_pair' => [], 'subtable_parents' => []];
}

function addRoute(array &$catalog, string $from, string $fromColumn, string $to, string $toColumn = 'id', bool $default = true): string
{
    $relationshipId = BuilderRelationshipCatalogService::relationshipId($from, $fromColumn, $to, $toColumn);
    $pairId = BuilderRelationshipCatalogService::pairId($from, $to);
    $catalog['relationships_by_id'][$relationshipId] = [
        'relationship_id' => $relationshipId,
        'pair_id' => $pairId,
        'from_table' => $from,
        'from_column' => $fromColumn,
        'to_table' => $to,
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

function buildFolioFixtureCatalog(array $rows, array $subtables = []): array
{
    $columns = [];
    $overlayRows = [];
    foreach ($rows as $row) {
        list($from, $fromColumn, $to, $toColumn, $default) = $row;
        foreach ([[$from, $fromColumn], [$to, $toColumn]] as $endpoint) {
            list($table, $column) = $endpoint;
            $columns[$table] = $columns[$table] ?? [];
            $columns[$table][] = ['name' => $column, 'type' => 'uuid'];
        }
        $overlayRows[] = [
            'fromTable' => $from,
            'fromColumn' => $fromColumn,
            'toTable' => $to,
            'toColumn' => $toColumn,
            'label' => 'Synthetic relationship',
            'default' => $default,
        ];
    }
    return BuilderRelationshipCatalogService::buildWithSubtables(
        [],
        [],
        $columns,
        $subtables,
        ['version' => 1, 'relationships' => $overlayRows]
    );
}

function assertRoute(
    array $prepared,
    string $from,
    string $to,
    array $expectedChain,
    string $message
): array {
    $path = BuilderPathSearchService::findShortestPath($prepared, [$from], [$to]);
    expectRouteCost(($path['chain'] ?? null) === $expectedChain, $message);
    return $path;
}

function normalizedRelationshipIds(array $normalized, array $catalog): array
{
    $ids = [];
    foreach (($normalized['joins'] ?? []) as $join) {
        $found = null;
        foreach (($catalog['relationships_by_id'] ?? []) as $relationshipId => $relationship) {
            $forward = $join['from_table'] === $relationship['from_table']
                && $join['from_column'] === $relationship['from_column']
                && $join['to_table'] === $relationship['to_table']
                && $join['to_column'] === $relationship['to_column'];
            $reverse = $join['from_table'] === $relationship['to_table']
                && $join['from_column'] === $relationship['to_column']
                && $join['to_table'] === $relationship['from_table']
                && $join['to_column'] === $relationship['from_column'];
            if ($forward || $reverse) {
                $found = $relationship['relationship_id'] ?? $relationshipId;
                break;
            }
        }
        expectRouteCost($found !== null, 'Every compiled join must resolve to one catalog relationship ID.');
        $ids[] = $found;
    }
    return $ids;
}

function displayedRelationshipIds(array $prepared, array $tables): array
{
    $joined = [(string)$tables[0] => true];
    $ids = [];
    foreach (array_slice($tables, 1) as $target) {
        $path = BuilderPathSearchService::findShortestPath($prepared, array_keys($joined), [(string)$target]);
        expectRouteCost($path !== null, 'Displayed tree search must connect selected table ' . $target . '.');
        foreach ($path['joins'] as $relationship) {
            $ids[$relationship['relationship_id']] = true;
        }
        foreach ($path['chain'] as $table) {
            $joined[$table] = true;
        }
    }
    return array_keys($ids);
}

$lookupConstant = (new ReflectionClass(BuilderPathSearchCatalogService::class))
    ->getReflectionConstant('LOOKUP_TABLES')->getValue();
expectRouteCost($lookupConstant === [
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
], 'The lookup constant must contain exactly the explicit reviewed lookup tables.');
expectRouteCost(
    BuilderPathSearchService::isLookupTableName('users.users__t')
        && BuilderPathSearchService::isPolicyBlockedTable('users.users__t'),
    'Lookup and policy classification must recognize users.users__t by name without a relationship fixture.'
);
expectRouteCost(
    BuilderPathSearchService::isLookupTableName('fixture.synthetic_status__t')
        && BuilderPathSearchService::isLookupTableName('fixture.synthetic_policy__t')
        && BuilderPathSearchService::isLookupTableName('fixture.synthetic_type__t'),
    'The lookup suffix patterns must classify type, status and policy tables by name.'
);

$source = 'fixture.route_source__t';
$target = 'fixture.route_target__t';
$entityOne = 'fixture.route_entity_one__t';
$entityTwo = 'fixture.route_entity_two__t';
$lookup = 'inventory.location__t';
$lookupAlternative = emptyRouteCatalog();
addRoute($lookupAlternative, $source, 'location_id', $lookup);
addRoute($lookupAlternative, $lookup, 'target_id', $target);
addRoute($lookupAlternative, $source, 'entity_one_id', $entityOne);
addRoute($lookupAlternative, $entityOne, 'entity_two_id', $entityTwo);
addRoute($lookupAlternative, $entityTwo, 'target_id', $target);
$lookupSearch = BuilderPathSearchService::prepare($lookupAlternative);
$entityPath = assertRoute(
    $lookupSearch,
    $source,
    $target,
    [$source, $entityOne, $entityTwo, $target],
    'A three-join entity route must beat a shorter route through location.'
);
$lookupPaths = BuilderPathSearchService::findAllPathsInCatalog($lookupAlternative, $source, $target, 4);
expectRouteCost(
    count($lookupPaths) === 2
        && $lookupPaths[0]['chain'] === $entityPath['chain']
        && $lookupPaths[1]['chain'] === [$source, $lookup, $target],
    'All-path search must sort by the same route cost and retain the lookup route.'
);
$lookupOnly = emptyRouteCatalog();
addRoute($lookupOnly, $source, 'location_id', $lookup);
addRoute($lookupOnly, $lookup, 'target_id', $target);
assertRoute(
    BuilderPathSearchService::prepare($lookupOnly),
    $source,
    $target,
    [$source, $lookup, $target],
    'A lookup intermediate remains usable when it is the only route.'
);

$eventTables = [
    'circulation.loan__t',
    'circulation.request__t',
    'circulation.check_in__t',
    'orders.pieces__t',
    'finance.transaction__t',
];
foreach ($eventTables as $index => $event) {
    $origin = 'fixture.event_origin_' . $index . '__t';
    $safeOne = 'fixture.event_entity_one_' . $index . '__t';
    $safeTwo = 'fixture.event_entity_two_' . $index . '__t';
    $eventTarget = 'fixture.event_target_' . $index . '__t';
    $eventCatalog = emptyRouteCatalog();
    addRoute($eventCatalog, $origin, 'event_id', $event);
    addRoute($eventCatalog, $event, 'target_id', $eventTarget);
    addRoute($eventCatalog, $origin, 'entity_one_id', $safeOne);
    addRoute($eventCatalog, $safeOne, 'entity_two_id', $safeTwo);
    addRoute($eventCatalog, $safeTwo, 'target_id', $eventTarget);
    $prepared = BuilderPathSearchService::prepare($eventCatalog);
    $safePath = assertRoute(
        $prepared,
        $origin,
        $eventTarget,
        [$origin, $safeOne, $safeTwo, $eventTarget],
        $event . ' must lose as an intermediate to the longer entity route.'
    );
    $allPaths = BuilderPathSearchService::findAllPathsInCatalog($eventCatalog, $origin, $eventTarget, 4);
    expectRouteCost(
        count($allPaths) === 2 && $allPaths[0]['chain'] === $safePath['chain'],
        $event . ' all-path results must use the shared cost order.'
    );
}
$eventOnly = emptyRouteCatalog();
addRoute($eventOnly, $source, 'request_id', 'circulation.request__t');
addRoute($eventOnly, 'circulation.request__t', 'target_id', $target);
assertRoute(
    BuilderPathSearchService::prepare($eventOnly),
    $source,
    $target,
    [$source, 'circulation.request__t', $target],
    'An event intermediate remains usable when it is the only route.'
);

$endpointCatalog = emptyRouteCatalog();
$endpointOrigin = 'fixture.endpoint_origin__t';
$endpointLookup = 'inventory.location__t';
$endpointEvent = 'circulation.request__t';
$endpointFar = 'fixture.endpoint_far__t';
$endpointMiddle = 'fixture.endpoint_middle__t';
addRoute($endpointCatalog, $endpointOrigin, 'lookup_id', $endpointLookup);
addRoute($endpointCatalog, $endpointOrigin, 'event_id', $endpointEvent);
addRoute($endpointCatalog, $endpointOrigin, 'middle_id', $endpointMiddle);
addRoute($endpointCatalog, $endpointMiddle, 'far_id', $endpointFar);
$endpointSearch = BuilderPathSearchService::prepare($endpointCatalog);
$lookupEndpointPath = BuilderPathSearchService::findShortestPath(
    $endpointSearch,
    [$endpointOrigin],
    [$endpointLookup, $endpointFar]
);
$eventEndpointPath = BuilderPathSearchService::findShortestPath(
    $endpointSearch,
    [$endpointOrigin],
    [$endpointEvent, $endpointFar]
);
expectRouteCost(
    ($lookupEndpointPath['chain'] ?? null) === [$endpointOrigin, $endpointLookup]
        && ($eventEndpointPath['chain'] ?? null) === [$endpointOrigin, $endpointEvent],
    'A nearby lookup or event target must beat a farther ordinary target because endpoints are not penalized.'
);

$tieCatalog = emptyRouteCatalog();
$tieSource = 'fixture.tie_source__t';
$tieMiddle = 'fixture.tie_middle__t';
$tieTarget = 'fixture.tie_target__t';
$nonDefaultId = addRoute($tieCatalog, $tieSource, 'a_relation_id', $tieMiddle, 'id', false);
$defaultId = addRoute($tieCatalog, $tieSource, 'z_relation_id', $tieMiddle, 'id', true);
addRoute($tieCatalog, $tieMiddle, 'target_id', $tieTarget);
$defaultPath = assertRoute(
    BuilderPathSearchService::prepare($tieCatalog),
    $tieSource,
    $tieTarget,
    [$tieSource, $tieMiddle, $tieTarget],
    'The default relationship must win an equal-cost tie.'
);
expectRouteCost(
    $defaultPath['joins'][0]['relationship_id'] === $defaultId && $defaultId !== $nonDefaultId,
    'Default relationships must rank before relationship IDs.'
);

$rankCatalog = emptyRouteCatalog();
$rankSource = 'fixture.rank_source__t';
$rankLookup = 'inventory.location__t';
$shortTarget = 'fixture.rank_near_target__t';
$farTarget = 'fixture.rank_far_target__t';
addRoute($rankCatalog, $rankSource, 'z_lookup_id', $rankLookup);
addRoute($rankCatalog, $rankLookup, 'target_id', $shortTarget);
$previous = 'fixture.rank_ordinary_1__t';
addRoute($rankCatalog, $rankSource, 'a_ordinary_id', $previous);
for ($index = 2; $index <= 101; $index++) {
    $ordinary = 'fixture.rank_ordinary_' . $index . '__t';
    addRoute($rankCatalog, $previous, 'next_id', $ordinary);
    $previous = $ordinary;
}
addRoute($rankCatalog, $previous, 'target_id', $farTarget);
$rankPath = BuilderPathSearchService::findShortestPath(
    BuilderPathSearchService::prepare($rankCatalog),
    [$rankSource],
    [$shortTarget, $farTarget]
);
expectRouteCost(
    ($rankPath['chain'][count($rankPath['chain']) - 1] ?? null) === $farTarget
        && count($rankPath['joins']) === 102,
    'Equal-cost multi-target routes with different hop counts must use relationship-rank order.'
);

$subtable = 'inventory.location__t__opaque_array';
$nestedSubtable = 'inventory.location__t__opaque_array__nested';
$subtableCatalog = BuilderRelationshipCatalogService::buildWithSubtables(
    [],
    [],
    ['fixture.subtable_source__t' => [['name' => 'subtable_id', 'type' => 'uuid']]],
    [
        $subtable => [
            'parent' => 'inventory.location__t',
            'columns' => [['name' => 'id', 'type' => 'uuid']],
        ],
        $nestedSubtable => [
            'parent' => $subtable,
            'columns' => [['name' => 'id', 'type' => 'uuid']],
        ],
    ],
    ['version' => 1, 'relationships' => [[
        'fromTable' => 'fixture.subtable_source__t',
        'fromColumn' => 'subtable_id',
        'toTable' => $nestedSubtable,
        'toColumn' => 'id',
        'label' => 'Synthetic subtable edge',
        'default' => true,
    ]]]
);
expectRouteCost(
    ($subtableCatalog['subtable_parents'][$subtable] ?? null) === 'inventory.location__t'
        && ($subtableCatalog['subtable_parents'][$nestedSubtable] ?? null) === $subtable
        && !isset($subtableCatalog['relationships_by_id'][$subtable . '.id->inventory.location__t.id']),
    'Catalog construction must retain subtable parents even when the parent edge is skipped.'
);
$subtableLookups = BuilderPathSearchService::lookupTablesForCatalog($subtableCatalog);
expectRouteCost(
    isset($subtableLookups[$subtable], $subtableLookups[$nestedSubtable]),
    'Lookup classification must inherit through opaque nested subtables from parent metadata.'
);

$folioRows = [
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
$folioCatalog = buildFolioFixtureCatalog($folioRows);
$folioSearch = BuilderPathSearchService::prepare($folioCatalog);
$instance = 'inventory.instance__t';
$holdings = 'inventory.holdings_record__t';
$item = 'inventory.item__t';
$loan = 'circulation.loan__t';
$loanType = 'inventory.loan_type__t';
$materialType = 'inventory.material_type__t';
$fund = 'finance.fund__t';
$transaction = 'finance.transaction__t';
$namedRoutes = [
    [$instance, $item, [$instance, $holdings, $item]],
    [$item, $instance, [$item, $holdings, $instance]],
    [$instance, $loanType, [$instance, $holdings, $item, $loanType]],
    [$loanType, $instance, [$loanType, $item, $holdings, $instance]],
    [$instance, $materialType, [$instance, $holdings, $item, $materialType]],
    [$materialType, $instance, [$materialType, $item, $holdings, $instance]],
    [$holdings, $item, [$holdings, $item]],
    [$holdings, $instance, [$holdings, $instance]],
    [$loan, $holdings, [$loan, $item, $holdings]],
    [$fund, $transaction, [$fund, $transaction]],
    [$transaction, $fund, [$transaction, $fund]],
];
foreach ($namedRoutes as $route) {
    assertRoute($folioSearch, $route[0], $route[1], $route[2], 'Synthetic FOLIO route mismatch: ' . $route[0] . ' to ' . $route[1]);
}
$loanHoldingsPath = BuilderPathSearchService::findShortestPath($folioSearch, [$loan], [$holdings]);
expectRouteCost(
    ($loanHoldingsPath['joins'][0]['relationship_id'] ?? null)
        === 'circulation.loan__t.item_id->inventory.item__t.id',
    'The loan-to-location-to-holdings alternative must lose to the entity route through item.'
);

$fundId = 'finance.transaction__t.to_fund_id->finance.fund__t.id';
expectRouteCost(
    ($folioCatalog['defaults_by_pair'][BuilderRelationshipCatalogService::pairId($fund, $transaction)] ?? null)
        === $fundId,
    'The synthetic FOLIO-shaped fixture must retain to_fund_id as the fund-transaction default.'
);

$budgetCatalog = buildFolioFixtureCatalog([
    ['finance.budget__t', 'fiscal_year_id', 'finance.fiscal_year__t', 'id', true],
    ['finance.ledger__t', 'fiscal_year_one_id', 'finance.fiscal_year__t', 'id', true],
    ['finance.budget__t', 'fund_id', 'finance.fund__t', 'id', true],
    ['finance.fund__t', 'ledger_id', 'finance.ledger__t', 'id', true],
]);
$budgetSearch = BuilderPathSearchService::prepare($budgetCatalog);
$budgetTables = ['finance.budget__t', 'finance.ledger__t'];
$budgetDisplayedIds = displayedRelationshipIds($budgetSearch, $budgetTables);
$budgetNormalized = BuilderQueryDefinitionNormalizerService::normalizeWithCatalog(
    ['schemaIdentity' => 'ldlite', 'tables' => $budgetTables, 'joins' => 'auto'],
    [],
    $budgetCatalog
);
$budgetCompiledIds = normalizedRelationshipIds($budgetNormalized, $budgetCatalog);
expectRouteCost(
    $budgetDisplayedIds === $budgetCompiledIds
        && $budgetCompiledIds === [
            'finance.budget__t.fiscal_year_id->finance.fiscal_year__t.id',
            'finance.ledger__t.fiscal_year_one_id->finance.fiscal_year__t.id',
        ],
    'Budget-to-ledger display and compiled joins must match the c9d7d31 fiscal-year route.'
);

$selectedTables = [$instance, $holdings, $item, $loan];
$displayedIds = displayedRelationshipIds($folioSearch, $selectedTables);
$normalized = BuilderQueryDefinitionNormalizerService::normalizeWithCatalog(
    ['schemaIdentity' => 'ldlite', 'tables' => $selectedTables, 'joins' => 'auto'],
    [],
    $folioCatalog
);
$compiledIds = normalizedRelationshipIds($normalized, $folioCatalog);
expectRouteCost(
    $displayedIds === $compiledIds,
    'Displayed and compiled relationship IDs must match for instance, holdings, item and loan selected in order.'
);

$missingPairId = emptyRouteCatalog();
$missingPairId['relationships_by_id'] = [
    'fixture.pair_source__t.z_default_id->fixture.pair_target__t.id' => [
        'relationship_id' => 'fixture.pair_source__t.z_default_id->fixture.pair_target__t.id',
        'from_table' => 'fixture.pair_source__t',
        'from_column' => 'z_default_id',
        'to_table' => 'fixture.pair_target__t',
        'to_column' => 'id',
        'label' => 'Default without pair ID',
        'is_default' => true,
    ],
    'fixture.pair_source__t.a_alternative_id->fixture.pair_target__t.id' => [
        'relationship_id' => 'fixture.pair_source__t.a_alternative_id->fixture.pair_target__t.id',
        'from_table' => 'fixture.pair_source__t',
        'from_column' => 'a_alternative_id',
        'to_table' => 'fixture.pair_target__t',
        'to_column' => 'id',
        'label' => 'Alternative without pair ID',
        'is_default' => false,
    ],
];
$missingPairNormalized = BuilderQueryDefinitionNormalizerService::normalizeWithCatalog(
    [
        'schemaIdentity' => 'ldlite',
        'tables' => ['fixture.pair_source__t', 'fixture.pair_target__t'],
        'joins' => 'auto',
    ],
    [],
    $missingPairId
);
expectRouteCost(
    normalizedRelationshipIds($missingPairNormalized, $missingPairId) === [
        'fixture.pair_source__t.z_default_id->fixture.pair_target__t.id',
    ],
    'Normalizer must store the computed pair ID so a default survives catalogs without pair_id.'
);

fwrite(STDOUT, "Builder shared path search tests passed\n");
