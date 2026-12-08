<?php

function rpt044ExpectedSql(bool $oldCampusName = false): string
{
    $campusTable = $oldCampusName ? 'inventory."loc-campus__t"' : 'inventory.loccampus__t';
    return "SELECT\n"
        . "    mtt.name AS \"Material Type\",\n"
        . "    lct.name AS \"Campus\",\n"
        . "    COUNT(it.id) AS \"Item Count\"\n"
        . "FROM inventory.item__t it\n"
        . "LEFT JOIN inventory.material_type__t mtt ON it.material_type_id = mtt.id\n"
        . "LEFT JOIN inventory.location__t llt ON it.effective_location_id = llt.id\n"
        . "LEFT JOIN {$campusTable} lct ON llt.campus_id = lct.id\n"
        . "WHERE mtt.name LIKE :materialType\n"
        . "  AND lct.name LIKE :campusName\n"
        . "GROUP BY mtt.name, lct.name\n"
        . "ORDER BY mtt.name";
}

function rpt044ExpectedParameters(string $campusOptionsSql): array
{
    return [
        [
            'name' => 'materialType', 'type' => 'text', 'wrap' => 'like', 'label' => 'Material Type',
            'default' => '', 'required' => false, 'description' => 'Partial match on material type name',
            'placeholder' => 'Filter by material type',
        ],
        [
            'name' => 'campusName', 'type' => 'select', 'wrap' => 'like', 'label' => 'Campus',
            'default' => '', 'required' => false, 'description' => 'Filter by campus name',
            'options_sql' => $campusOptionsSql, 'placeholder' => 'All campuses',
        ],
    ];
}
