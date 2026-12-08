INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'collection-size',
  'Collection Size by College, Library and Location',
  'Counts distinct titles, holdings, and items by the selected college and grouping.',
  'Choose a college before running the report. Group results by College, Library, Location, Material type, or Library and material type. Library, material type, and item status filters are optional and independent. Rows sort by college and group names, with missing names (shown as (none)) last within each level. In the combined grouping, rows then sort by material type name, with missing material types (shown as (none)) last.

Titles counts distinct instances reached through the counted items; Holdings counts distinct holdings; Items counts distinct items. Titles and holdings do not add up across rows because a title can have items in more than one library or material type. Titles and holdings without items are not counted. Suppression is checked at the item level. With Exclude suppressed items selected, discovery_suppress false and NULL items are included. Items per title is NULL when a group has no title; the table displays null and CSV cells are empty.',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:groupBy AS text) AS group_by,
         CAST(:library AS text) AS library_id,
         CAST(:materialType AS text) AS material_type_id,
         CAST(:itemStatus AS text) AS item_status,
         CAST(:includeSuppressed AS text) AS include_suppressed
), keyed_items AS (
  SELECT
    CASE WHEN p.group_by = ''materialType'' AND p.college_id = ''__all__''
         THEN ''All colleges''
         ELSE COALESCE(campus.name, ''(none)'')
    END AS college_name,
    CASE WHEN p.group_by = ''materialType'' AND p.college_id = ''__all__''
         THEN NULL::text
         ELSE campus.name
    END AS college_sort_name,
    CASE p.group_by
      WHEN ''college'' THEN COALESCE(campus.name, ''(none)'')
      WHEN ''library'' THEN COALESCE(library.name, ''(none)'')
      WHEN ''location'' THEN COALESCE(location.name, ''(none)'')
      WHEN ''materialType'' THEN COALESCE(material_type.name, ''(none)'')
      ELSE COALESCE(library.name, ''(none)'')
    END AS group_name,
    CASE p.group_by
      WHEN ''college'' THEN campus.name
      WHEN ''library'' THEN library.name
      WHEN ''location'' THEN location.name
      WHEN ''materialType'' THEN material_type.name
      ELSE library.name
    END AS group_sort_name,
    CASE WHEN p.group_by = ''library-material-type''
         THEN COALESCE(material_type.name, ''(none)'')
         ELSE ''''
    END AS material_type_name,
    CASE WHEN p.group_by = ''library-material-type'' THEN material_type.name ELSE '''' END AS material_type_sort_name,
    CASE WHEN p.group_by = ''materialType'' AND p.college_id = ''__all__''
         THEN NULL::uuid
         ELSE location.campus_id
    END AS college_id_key,
    CASE p.group_by
      WHEN ''college'' THEN location.campus_id
      WHEN ''library'' THEN location.library_id
      WHEN ''location'' THEN item.effective_location_id
      WHEN ''materialType'' THEN item.material_type_id
      ELSE location.library_id
    END AS group_id_key,
    CASE WHEN p.group_by = ''library-material-type''
         THEN item.material_type_id
         ELSE NULL::uuid
    END AS material_type_id_key,
    holdings.instance_id AS instance_id,
    holdings.id AS holdings_id,
    item.id AS item_id
  FROM inventory.item__t AS item
  CROSS JOIN params AS p
  LEFT JOIN inventory.location__t AS location ON location.id = item.effective_location_id
  LEFT JOIN inventory.loclibrary__t AS library ON library.id = location.library_id
  LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id
  LEFT JOIN inventory.holdings_record__t AS holdings ON holdings.id = item.holdings_record_id
  LEFT JOIN inventory.material_type__t AS material_type ON material_type.id = item.material_type_id
  WHERE (p.college_id = ''__all__'' OR location.campus_id::text = p.college_id)
    AND (p.library_id = '''' OR location.library_id::text = p.library_id)
    AND (p.material_type_id = '''' OR item.material_type_id::text = p.material_type_id)
    AND (p.item_status = '''' OR item.status__name = p.item_status)
    AND (p.include_suppressed = ''yes'' OR item.discovery_suppress IS NOT TRUE)
)
SELECT college_name AS "College",
       group_name AS "Group",
       material_type_name AS "Material type",
       COUNT(DISTINCT instance_id) AS "Titles",
       COUNT(DISTINCT holdings_id) AS "Holdings",
       COUNT(DISTINCT item_id) AS "Items",
       ROUND(COUNT(DISTINCT item_id)::numeric / NULLIF(COUNT(DISTINCT instance_id), 0), 2) AS "Items per title"
FROM keyed_items
GROUP BY college_name, college_sort_name, group_name, group_sort_name, material_type_name, material_type_sort_name,
         college_id_key, group_id_key, material_type_id_key
ORDER BY college_sort_name NULLS LAST, group_sort_name NULLS LAST, material_type_sort_name COLLATE "C" NULLS LAST,
         college_id_key, group_id_key, material_type_id_key
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus) AS choices ORDER BY sort, label"},{"name":"groupBy","type":"select","label":"Group by","required":true,"default":"library","description":"Choose the grouping for the output rows.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''college'', ''College'', 0), (''library'', ''Library'', 1), (''location'', ''Location'', 2), (''materialType'', ''Material type'', 3), (''library-material-type'', ''Library and material type'', 4)) AS choices(value, label, sort) ORDER BY sort"},{"name":"library","type":"select","label":"Library","required":false,"default":"","description":"Optional exact library filter.","placeholder":"All libraries","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT library.id::text AS value, COALESCE(campus.code || '' · '', '''') || library.name AS label FROM inventory.loclibrary__t AS library LEFT JOIN inventory.loccampus__t AS campus ON campus.id = library.campus_id) AS choices ORDER BY label, value"},{"name":"materialType","type":"select","label":"Material type","required":false,"default":"","description":"Optional exact material type filter.","placeholder":"All material types","options_db":"folio","options_sql":"SELECT material_type.id::text AS value, material_type.name AS label FROM inventory.material_type__t AS material_type ORDER BY label, value"},{"name":"itemStatus","type":"select","label":"Item status","required":false,"default":"","description":"Optional exact item status filter.","placeholder":"All statuses","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''Available'', ''Available'', 0), (''Checked out'', ''Checked out'', 1), (''Missing'', ''Missing'', 2), (''Long missing'', ''Long missing'', 3), (''Aged to lost'', ''Aged to lost'', 4), (''Declared lost'', ''Declared lost'', 5), (''Lost and paid'', ''Lost and paid'', 6), (''Claimed returned'', ''Claimed returned'', 7), (''In process'', ''In process'', 8), (''In process (non-requestable)'', ''In process (non-requestable)'', 9), (''In transit'', ''In transit'', 10), (''Awaiting pickup'', ''Awaiting pickup'', 11), (''Awaiting delivery'', ''Awaiting delivery'', 12), (''Paged'', ''Paged'', 13), (''On order'', ''On order'', 14), (''Order closed'', ''Order closed'', 15), (''Restricted'', ''Restricted'', 16), (''Unavailable'', ''Unavailable'', 17), (''Unknown'', ''Unknown'', 18), (''Withdrawn'', ''Withdrawn'', 19), (''Intellectual item'', ''Intellectual item'', 20)) AS choices(value, label, sort) ORDER BY sort"},{"name":"includeSuppressed","type":"select","label":"Include suppressed","required":true,"default":"no","description":"Suppression applies at the item level. Exclude keeps discovery_suppress false and NULL; include counts all items.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''no'', ''Exclude suppressed items'', 0), (''yes'', ''Include suppressed items'', 1)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'collection-size');
