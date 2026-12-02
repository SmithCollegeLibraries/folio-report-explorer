<?php

require_once __DIR__ . '/../services/BuilderRelationshipCatalogService.php';

use app\services\BuilderRelationshipCatalogService;

function expectCatalog($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

$legacy = [
    'inventory_items' => [
        'parents' => [[
            'parent_table' => 'inventory_locations',
            'parent_column' => 'id',
            'local_column' => 'effective_location_id',
            'foreign_key' => 'inventory_items_effective_location_id_fkey',
        ]],
        'children' => [],
    ],
];
$mapping = [
    'inventory_items' => 'inventory.item__t',
    'inventory_locations' => 'inventory.location__t',
];
$columns = [
    'inventory.item__t' => [
        ['name' => 'effective_location_id'],
        ['name' => 'permanent_location_id'],
        ['name' => 'temporary_location_id'],
    ],
    'inventory.location__t' => [['name' => 'id']],
];
$overlay = [
    'version' => 1,
    'relationships' => [
        [
            'fromTable' => 'inventory.item__t',
            'fromColumn' => 'effective_location_id',
            'toTable' => 'inventory.location__t',
            'toColumn' => 'id',
            'label' => 'Effective location',
            'default' => true,
        ],
        [
            'fromTable' => 'inventory.item__t',
            'fromColumn' => 'permanent_location_id',
            'toTable' => 'inventory.location__t',
            'toColumn' => 'id',
            'label' => 'Permanent location',
            'default' => false,
        ],
        [
            'fromTable' => 'inventory.item__t',
            'fromColumn' => 'missing_location_id',
            'toTable' => 'inventory.location__t',
            'toColumn' => 'id',
            'label' => 'Invalid location',
            'default' => false,
        ],
    ],
];

$catalog = BuilderRelationshipCatalogService::build($legacy, $mapping, $columns, $overlay);
$pairId = BuilderRelationshipCatalogService::pairId('inventory.item__t', 'inventory.location__t');
$defaultId = 'inventory.item__t.effective_location_id->inventory.location__t.id';
$permanentId = 'inventory.item__t.permanent_location_id->inventory.location__t.id';

expectCatalog(count($catalog['relationships_by_pair'][$pairId]) === 2, 'Expected two valid direct item-location relationships.');
expectCatalog($catalog['defaults_by_pair'][$pairId] === $defaultId, 'Effective location must be the curated default.');
expectCatalog(isset($catalog['relationships_by_id'][$permanentId]), 'Permanent location must be present.');
expectCatalog($catalog['relationships_by_id'][$defaultId]['source'] === 'overlay', 'Overlay must enrich the generated relationship.');
expectCatalog(count($catalog['warnings']) === 1, 'Invalid overlay columns must produce one isolated warning.');

$missingOverlay = BuilderRelationshipCatalogService::loadOverlay(__DIR__ . '/missing-builder-overlay.json');
$missingCatalog = BuilderRelationshipCatalogService::build($legacy, $mapping, $columns, $missingOverlay);
expectCatalog(
    count($missingCatalog['relationships_by_id']) === 1,
    'A missing overlay must preserve generated relationships.'
);
expectCatalog(
    count($missingCatalog['warnings']) === 1
        && strpos($missingCatalog['warnings'][0], 'could not be read') !== false,
    'A missing overlay must surface a safe catalog warning.'
);

$invalidJsonPath = tempnam(sys_get_temp_dir(), 'builder-overlay-invalid-json-');
file_put_contents($invalidJsonPath, '{invalid');
$invalidJsonCatalog = BuilderRelationshipCatalogService::build(
    $legacy,
    $mapping,
    $columns,
    BuilderRelationshipCatalogService::loadOverlay($invalidJsonPath)
);
unlink($invalidJsonPath);
expectCatalog(
    count($invalidJsonCatalog['relationships_by_id']) === 1,
    'Malformed overlay JSON must preserve generated relationships.'
);
expectCatalog(
    count($invalidJsonCatalog['warnings']) === 1
        && strpos($invalidJsonCatalog['warnings'][0], 'valid JSON') !== false,
    'Malformed overlay JSON must surface a safe catalog warning.'
);

$invalidShapePath = tempnam(sys_get_temp_dir(), 'builder-overlay-invalid-shape-');
file_put_contents($invalidShapePath, json_encode(['relationships' => [
    'named-entry' => [
        'fromTable' => 'inventory.item__t',
        'fromColumn' => 'permanent_location_id',
        'toTable' => 'inventory.location__t',
        'toColumn' => 'id',
    ],
]]));
$invalidShapeCatalog = BuilderRelationshipCatalogService::build(
    $legacy,
    $mapping,
    $columns,
    BuilderRelationshipCatalogService::loadOverlay($invalidShapePath)
);
unlink($invalidShapePath);
expectCatalog(
    count($invalidShapeCatalog['relationships_by_id']) === 1,
    'A structurally invalid overlay must preserve generated relationships.'
);
expectCatalog(
    count($invalidShapeCatalog['warnings']) === 1
        && strpos($invalidShapeCatalog['warnings'][0], 'relationships list') !== false,
    'A structurally invalid overlay must surface a safe catalog warning.'
);

$invalidEntryPath = tempnam(sys_get_temp_dir(), 'builder-overlay-invalid-entry-');
file_put_contents($invalidEntryPath, json_encode(['version' => 1, 'relationships' => ['not-an-object']]));
$invalidEntryCatalog = BuilderRelationshipCatalogService::build(
    $legacy,
    $mapping,
    $columns,
    BuilderRelationshipCatalogService::loadOverlay($invalidEntryPath)
);
unlink($invalidEntryPath);
expectCatalog(
    count($invalidEntryCatalog['relationships_by_id']) === 1,
    'An invalid overlay entry must not remove generated relationships.'
);
expectCatalog(
    count($invalidEntryCatalog['warnings']) === 1
        && strpos($invalidEntryCatalog['warnings'][0], 'entry 0') !== false,
    'An invalid overlay entry must surface a safe catalog warning.'
);

$committedOverlay = BuilderRelationshipCatalogService::loadOverlay(
    __DIR__ . '/../data/builder_relationship_overrides.json'
);
$syntheticColumns = [];
foreach ($committedOverlay['relationships'] as $entry) {
    $fromTable = $entry['fromTable'];
    $fromColumn = $entry['fromColumn'];
    $toTable = $entry['toTable'];
    foreach ([[$fromTable, $fromColumn], [$toTable, $entry['toColumn']]] as $endpoint) {
        list($table, $column) = $endpoint;
        if (!isset($syntheticColumns[$table])) {
            $syntheticColumns[$table] = [];
        }
        $present = false;
        foreach ($syntheticColumns[$table] as $definition) {
            if ($definition['name'] === $column) {
                $present = true;
                break;
            }
        }
        if (!$present) {
            $syntheticColumns[$table][] = ['name' => $column, 'type' => 'uuid'];
        }
    }
}

$expectedRelationships = [
    'inventory.instance__t.status_id->inventory.instance_status__t.id',
    'inventory.instance__t.mode_of_issuance_id->inventory.mode_of_issuance__t.id',
    'inventory.holdings_record__t.holdings_type_id->inventory.holdings_type__t.id',
    'inventory.holdings_record__t.call_number_type_id->inventory.call_number_type__t.id',
    'inventory.holdings_record__t.ill_policy_id->inventory.ill_policy__t.id',
    'inventory.holdings_record__t.temporary_location_id->inventory.location__t.id',
    'inventory.item__t.item_damaged_status_id->inventory.item_damaged_status__t.id',
    'inventory.item__t.temporary_loan_type_id->inventory.loan_type__t.id',
    'inventory.item__t.permanent_loan_type_id->inventory.loan_type__t.id',
    'inventory.item__t.item_level_call_number_type_id->inventory.call_number_type__t.id',
    'inventory.item__t.effective_call_number_components__type_id->inventory.call_number_type__t.id',
    'inventory.item__t.in_transit_destination_service_point_id->inventory.service_point__t.id',
    'inventory.item__t.last_check_in__service_point_id->inventory.service_point__t.id',
    'inventory.instance_relationship__t.sub_instance_id->inventory.instance__t.id',
    'inventory.instance_relationship__t.super_instance_id->inventory.instance__t.id',
    'inventory.instance_relationship__t.instance_relationship_type_id->inventory.instance_relationship_type__t.id',
    'inventory.preceding_suceeding_titles__t.succeeding_instance_id->inventory.instance__t.id',
    'inventory.bound_width_parts__t.item_id->inventory.item__t.id',
    'circulation.loan__t.item_id->inventory.item__t.id',
    'circulation.request__t.item_id->inventory.item__t.id',
    'circulation.request__t.holdings_record_id->inventory.holdings_record__t.id',
    'circulation.request__t.instance_id->inventory.instance__t.id',
    'circulation.check_in__t.item_id->inventory.item__t.id',
    'orders.po_line__t.instance_id->inventory.instance__t.id',
    'orders.pieces__t.item_id->inventory.item__t.id',
    'orders.pieces__t.holding_id->inventory.holdings_record__t.id',
    'orders.order_invoice_relationship__t.invoice_id->invoice.invoices__t.id',
    'invoice.invoice_lines__t.po_line_id->orders.po_line__t.id',
    'finance.transaction__t.from_fund_id->finance.fund__t.id',
    'finance.transaction__t.expense_class_id->finance.expense_class__t.id',
    'finance.fund__t.fund_type_id->finance.fund_type__t.id',
];
$reviewedCatalog = BuilderRelationshipCatalogService::build(
    [],
    [],
    $syntheticColumns,
    $committedOverlay
);
expectCatalog(
    count($reviewedCatalog['relationships_by_id']) === 37,
    'The overlay must contain the reviewed links and existing/default alternatives.'
);
foreach ($expectedRelationships as $relationshipId) {
    expectCatalog(
        isset($reviewedCatalog['relationships_by_id'][$relationshipId]),
        'The catalog must include reviewed relationship ' . $relationshipId . '.'
    );
}

$expectedDefaults = [
    BuilderRelationshipCatalogService::pairId('inventory.item__t', 'inventory.location__t')
        => 'inventory.item__t.effective_location_id->inventory.location__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.holdings_record__t', 'inventory.location__t')
        => 'inventory.holdings_record__t.effective_location_id->inventory.location__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.preceding_suceeding_titles__t', 'inventory.instance__t')
        => 'inventory.preceding_suceeding_titles__t.preceding_instance_id->inventory.instance__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.instance_relationship__t', 'inventory.instance__t')
        => 'inventory.instance_relationship__t.super_instance_id->inventory.instance__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.item__t', 'inventory.call_number_type__t')
        => 'inventory.item__t.effective_call_number_components__type_id->inventory.call_number_type__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.item__t', 'inventory.service_point__t')
        => 'inventory.item__t.last_check_in__service_point_id->inventory.service_point__t.id',
    BuilderRelationshipCatalogService::pairId('inventory.item__t', 'inventory.loan_type__t')
        => 'inventory.item__t.permanent_loan_type_id->inventory.loan_type__t.id',
    BuilderRelationshipCatalogService::pairId('finance.transaction__t', 'finance.fund__t')
        => 'finance.transaction__t.to_fund_id->finance.fund__t.id',
];
foreach ($expectedDefaults as $pairId => $relationshipId) {
    expectCatalog(
        $reviewedCatalog['defaults_by_pair'][$pairId] === $relationshipId,
        'The curated default for ' . $pairId . ' must be ' . $relationshipId . '.'
    );
}
expectCatalog(
    in_array('permanent_loan_type_id', array_column($syntheticColumns['inventory.item__t'], 'name'), true)
        && in_array('id', array_column($syntheticColumns['inventory.loan_type__t'], 'name'), true),
    'The permanent loan-type default must have both synthetic UUID columns present.'
);
expectCatalog(
    $reviewedCatalog['relationships_by_id']['finance.transaction__t.from_fund_id->finance.fund__t.id']['label']
        === 'From fund'
        && $reviewedCatalog['relationships_by_id']['finance.transaction__t.to_fund_id->finance.fund__t.id']['label']
        === 'To fund',
    'Transaction fund relationship labels must distinguish from-fund and to-fund links.'
);

$columnsWithoutLoanItem = $syntheticColumns;
$columnsWithoutLoanItem['circulation.loan__t'] = array_values(array_filter(
    $columnsWithoutLoanItem['circulation.loan__t'],
    function (array $column): bool { return $column['name'] !== 'item_id'; }
));
$missingReviewedCatalog = BuilderRelationshipCatalogService::build(
    [],
    [],
    $columnsWithoutLoanItem,
    $committedOverlay
);
expectCatalog(
    count($missingReviewedCatalog['relationships_by_id']) === 36
        && !isset($missingReviewedCatalog['relationships_by_id']['circulation.loan__t.item_id->inventory.item__t.id']),
    'A missing reviewed column must skip only its own relationship.'
);
foreach ($expectedRelationships as $relationshipId) {
    if ($relationshipId === 'circulation.loan__t.item_id->inventory.item__t.id') {
        continue;
    }
    expectCatalog(
        isset($missingReviewedCatalog['relationships_by_id'][$relationshipId]),
        'A missing column must preserve other reviewed relationship ' . $relationshipId . '.'
    );
}
expectCatalog(
    count($missingReviewedCatalog['warnings']) === 1
        && strpos($missingReviewedCatalog['warnings'][0], 'circulation.loan__t.item_id') !== false,
    'A missing reviewed column must produce one isolated warning.'
);

fwrite(STDOUT, "Builder relationship catalog test passed\n");
