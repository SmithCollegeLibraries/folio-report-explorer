INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'shelf-list-by-location',
  'Shelf List by Location',
  'Lists items in shelf order for one selected effective location.',
  'Choose a college and a location. A location from another college returns no rows; All colleges permits any location. A larger location shows its first 10000 items in shelf order in both the table and CSV. Suppression applies at the item level. Exclude suppressed items keeps discovery_suppress false and NULL; include shows all items.',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:location AS text) AS location_id,
         CAST(:itemStatus AS text) AS item_status,
         CAST(:includeSuppressed AS text) AS include_suppressed
),
picked AS (
  SELECT item.id,
         item.holdings_record_id,
         item.material_type_id,
         item.effective_call_number_components__call_number,
         item.volume,
         item.enumeration,
         item.copy_number,
         item.barcode,
         item.status__name,
         item.last_check_in__date_time,
         item.hrid,
         item.effective_shelving_order
  FROM inventory.item__t AS item
  CROSS JOIN params AS p
  WHERE item.effective_location_id IN (
    SELECT location.id
    FROM inventory.location__t AS location
    LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id
    WHERE location.id::text = p.location_id
      AND (p.college_id = ''__all__'' OR campus.id::text = p.college_id)
  )
    AND (p.item_status = '''' OR item.status__name = p.item_status)
    AND (p.include_suppressed = ''yes'' OR item.discovery_suppress IS NOT TRUE)
  ORDER BY item.effective_shelving_order NULLS LAST,
           item.effective_call_number_components__call_number NULLS LAST,
           item.id
  LIMIT 10000
)
SELECT item.effective_call_number_components__call_number AS "Call number",
       NULLIF(CONCAT_WS('' '', NULLIF(BTRIM(item.volume), ''''), NULLIF(BTRIM(item.enumeration), '''')), '''') AS "Volume/enumeration",
       item.copy_number AS "Copy",
       item.barcode AS "Barcode",
       instance.title AS "Title",
       item.status__name AS "Status",
       COALESCE(material_type.name, ''(none)'') AS "Material type",
       (item.last_check_in__date_time AT TIME ZONE ''America/New_York'')::date AS "Last check-in",
       item.hrid AS "Item HRID"
FROM picked AS item
LEFT JOIN inventory.holdings_record__t AS holdings ON holdings.id = item.holdings_record_id
LEFT JOIN inventory.instance__t AS instance ON instance.id = holdings.instance_id
LEFT JOIN inventory.material_type__t AS material_type ON material_type.id = item.material_type_id
ORDER BY item.effective_shelving_order NULLS LAST,
         item.effective_call_number_components__call_number NULLS LAST,
         item.id
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus WHERE campus.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"location","type":"select","label":"Location","required":true,"description":"Choose one effective location. This list is independent of the college selection; a mismatched college and location returns no rows.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a location''::text AS label, 0 AS sort UNION ALL SELECT location.id::text, COALESCE(campus.code || '' · '', '''') || COALESCE(location.name, ''(none)''), 1 FROM inventory.location__t AS location LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id WHERE location.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"itemStatus","type":"select","label":"Item status","required":false,"description":"Optional exact item status filter.","placeholder":"Any status","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''Available'', ''Available'', 0), (''Checked out'', ''Checked out'', 1), (''Missing'', ''Missing'', 2), (''Long missing'', ''Long missing'', 3), (''Aged to lost'', ''Aged to lost'', 4), (''Declared lost'', ''Declared lost'', 5), (''Lost and paid'', ''Lost and paid'', 6), (''Claimed returned'', ''Claimed returned'', 7), (''In process'', ''In process'', 8), (''In process (non-requestable)'', ''In process (non-requestable)'', 9), (''In transit'', ''In transit'', 10), (''Awaiting pickup'', ''Awaiting pickup'', 11), (''Awaiting delivery'', ''Awaiting delivery'', 12), (''Paged'', ''Paged'', 13), (''On order'', ''On order'', 14), (''Order closed'', ''Order closed'', 15), (''Restricted'', ''Restricted'', 16), (''Unavailable'', ''Unavailable'', 17), (''Unknown'', ''Unknown'', 18), (''Withdrawn'', ''Withdrawn'', 19), (''Intellectual item'', ''Intellectual item'', 20)) AS choices(value, label, sort) ORDER BY sort"},{"name":"includeSuppressed","type":"select","label":"Include suppressed","required":true,"default":"no","description":"Suppression applies at the item level. Exclude keeps discovery_suppress false and NULL; include shows all items.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''no'', ''Exclude suppressed items'', 0), (''yes'', ''Include suppressed items'', 1)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'shelf-list-by-location');

INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'items-in-temporary-location',
  'Items in a Temporary Location',
  'Lists items assigned to an item-level temporary location with their home location.',
  'Lists item-level temporary locations only; holdings-level temporary locations are not included. College and Library describe the item home location, using the item permanent location or its holdings permanent location when the item has none. Suppression applies at the item level. Exclude suppressed items keeps discovery_suppress false and NULL; include shows all items. The table and CSV are capped at 10000 rows.',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:library AS text) AS library_id,
         CAST(:includeSuppressed AS text) AS include_suppressed
)
SELECT item.barcode AS "Barcode",
       instance.title AS "Title",
       item.effective_call_number_components__call_number AS "Call number",
       COALESCE(home_location.name, ''(none)'') AS "Permanent location",
       COALESCE(temporary_location.name, ''(none)'') AS "Temporary location",
       COALESCE(effective_location.name, ''(none)'') AS "Effective location",
       item.status__name AS "Status",
       (item.metadata__updated_date AT TIME ZONE ''America/New_York'')::date AS "Last updated"
FROM inventory.item__t AS item
CROSS JOIN params AS p
LEFT JOIN inventory.holdings_record__t AS holdings ON holdings.id = item.holdings_record_id
LEFT JOIN inventory.instance__t AS instance ON instance.id = holdings.instance_id
LEFT JOIN inventory.location__t AS home_location ON home_location.id = COALESCE(item.permanent_location_id, holdings.permanent_location_id)
LEFT JOIN inventory.loccampus__t AS campus ON campus.id = home_location.campus_id
LEFT JOIN inventory.loclibrary__t AS library ON library.id = home_location.library_id
LEFT JOIN inventory.location__t AS temporary_location ON temporary_location.id = item.temporary_location_id
LEFT JOIN inventory.location__t AS effective_location ON effective_location.id = item.effective_location_id
WHERE item.temporary_location_id IS NOT NULL
  AND (p.college_id = ''__all__'' OR campus.id::text = p.college_id)
  AND (p.library_id = '''' OR library.id::text = p.library_id)
  AND (p.include_suppressed = ''yes'' OR item.discovery_suppress IS NOT TRUE)
ORDER BY home_location.name NULLS LAST, temporary_location.name NULLS LAST,
         item.effective_shelving_order NULLS LAST, item.id
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus WHERE campus.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"library","type":"select","label":"Library","required":false,"description":"Optional exact library filter by the item home location.","placeholder":"All libraries","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT library.id::text AS value, COALESCE(campus.code || '' · '', '''') || COALESCE(library.name, ''(none)'') AS label FROM inventory.loclibrary__t AS library LEFT JOIN inventory.loccampus__t AS campus ON campus.id = library.campus_id WHERE library.id IS NOT NULL) AS choices ORDER BY label, value"},{"name":"includeSuppressed","type":"select","label":"Include suppressed","required":true,"default":"no","description":"Suppression applies at the item level. Exclude keeps discovery_suppress false and NULL; include shows all items.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''no'', ''Exclude suppressed items'', 0), (''yes'', ''Include suppressed items'', 1)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'items-in-temporary-location');

INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'location-directory',
  'Location Directory',
  'Lists active and inactive locations with item counts by effective location.',
  'Choose a college or All colleges. Item counts include suppressed items and count every item whose effective location matches the location. Locations with no matching items show 0. Locations with an unknown active state appear only under All locations. The table and CSV are capped at 10000 rows.',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:active AS text) AS active_filter
),
counts AS (
  SELECT item.effective_location_id AS location_id,
         COUNT(*) AS item_count
  FROM inventory.item__t AS item
  GROUP BY item.effective_location_id
)
SELECT COALESCE(campus.name, ''(none)'') AS "College",
       COALESCE(library.name, ''(none)'') AS "Library",
       COALESCE(location.name, ''(none)'') AS "Location name",
       location.code AS "Code",
       location.discovery_display_name AS "Discovery display name",
       CASE WHEN location.is_active IS TRUE THEN ''Yes''
            WHEN location.is_active IS FALSE THEN ''No''
            ELSE ''(unknown)'' END AS "Active",
       COALESCE(counts.item_count, 0) AS "Items"
FROM inventory.location__t AS location
CROSS JOIN params AS p
LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id
LEFT JOIN inventory.loclibrary__t AS library ON library.id = location.library_id
LEFT JOIN counts ON counts.location_id = location.id
WHERE location.id IS NOT NULL
  AND (p.college_id = ''__all__'' OR campus.id::text = p.college_id)
  AND (p.active_filter = ''all''
       OR (p.active_filter = ''yes'' AND location.is_active IS TRUE)
       OR (p.active_filter = ''no'' AND location.is_active IS FALSE))
ORDER BY campus.name NULLS LAST, library.name NULLS LAST, location.name NULLS LAST, location.id
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus WHERE campus.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"active","type":"select","label":"Active","required":true,"default":"all","description":"Choose all locations, active locations, or inactive locations.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''all'', ''All locations'', 0), (''yes'', ''Active'', 1), (''no'', ''Inactive'', 2)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'location-directory');
