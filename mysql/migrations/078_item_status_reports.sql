INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'item-status-by-library',
  'Item Status by Library',
  'Counts items by college and library, with one column for each FOLIO status.',
  'Choose a college before running the report. All colleges combines every campus. Suppression applies at the item level. Exclude suppressed items keeps discovery_suppress false and NULL; include counts all items. Each item is counted in exactly one status column. Other includes NULL and statuses outside the named list. Total equals the sum of all status columns. Missing library names display as (none).',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:includeSuppressed AS text) AS include_suppressed
),
counts AS (
  SELECT item.effective_location_id AS location_id,
         item.status__name AS status_name,
         COUNT(*) AS n
  FROM inventory.item__t AS item
  CROSS JOIN params AS p
  WHERE p.include_suppressed = ''yes'' OR item.discovery_suppress IS NOT TRUE
  GROUP BY item.effective_location_id, item.status__name
)
SELECT COALESCE(MIN(campus.name), ''(none)'') AS "College",
       COALESCE(MIN(library.name), ''(none)'') AS "Library",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Available''), 0) AS "Available",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Checked out''), 0) AS "Checked out",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Missing''), 0) AS "Missing",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Long missing''), 0) AS "Long missing",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Aged to lost''), 0) AS "Aged to lost",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Declared lost''), 0) AS "Declared lost",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Lost and paid''), 0) AS "Lost and paid",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Claimed returned''), 0) AS "Claimed returned",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''In process''), 0) AS "In process",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''In process (non-requestable)''), 0) AS "In process (non-requestable)",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''In transit''), 0) AS "In transit",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Awaiting pickup''), 0) AS "Awaiting pickup",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Awaiting delivery''), 0) AS "Awaiting delivery",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Paged''), 0) AS "Paged",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''On order''), 0) AS "On order",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Order closed''), 0) AS "Order closed",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Restricted''), 0) AS "Restricted",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Unavailable''), 0) AS "Unavailable",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Unknown''), 0) AS "Unknown",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Withdrawn''), 0) AS "Withdrawn",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name = ''Intellectual item''), 0) AS "Intellectual item",
       COALESCE(SUM(c.n) FILTER (WHERE c.status_name IS NULL OR c.status_name NOT IN (
         ''Available'', ''Checked out'', ''Missing'', ''Long missing'', ''Aged to lost'', ''Declared lost'',
         ''Lost and paid'', ''Claimed returned'', ''In process'', ''In process (non-requestable)'',
         ''In transit'', ''Awaiting pickup'', ''Awaiting delivery'', ''Paged'', ''On order'', ''Order closed'',
         ''Restricted'', ''Unavailable'', ''Unknown'', ''Withdrawn'', ''Intellectual item''
       )), 0) AS "Other",
       SUM(c.n) AS "Total"
FROM counts AS c
CROSS JOIN params AS p
LEFT JOIN inventory.location__t AS location ON location.id = c.location_id
LEFT JOIN inventory.loclibrary__t AS library ON library.id = location.library_id
LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id
WHERE (p.college_id = ''__all__'' OR campus.id::text = p.college_id)
GROUP BY location.campus_id, location.library_id
ORDER BY MIN(campus.name) NULLS LAST, MIN(library.name) NULLS LAST,
         location.campus_id, location.library_id
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus WHERE campus.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"includeSuppressed","type":"select","label":"Include suppressed","required":true,"default":"no","description":"Suppression applies at the item level. Exclude keeps discovery_suppress false and NULL; include counts all items.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''no'', ''Exclude suppressed items'', 0), (''yes'', ''Include suppressed items'', 1)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'item-status-by-library');

INSERT INTO `report_templates`
  (`slug`, `name`, `description`, `help_text`, `category`, `sql_template`, `parameters`,
   `data_source`, `default_limit`, `is_active`, `created_by`)
SELECT
  'missing-and-lost-items',
  'Missing and Lost Items',
  'Lists missing, lost, and claimed returned items with optional library and status-date filters.',
  'Choose a college before running the report. Status groups include Missing and Long missing; Aged to lost, Declared lost, and Lost and paid; or Claimed returned. Status date bounds are inclusive calendar days in America/New_York. An item with no status date appears when neither bound is set and is excluded when either bound is set. Suppression applies at the item level. Exclude suppressed items keeps discovery_suppress false and NULL; include shows all items. A large selection shows only its first 10000 items in library, location, and shelf order; narrow it by choosing a Library or status dates. The table and CSV are capped at 10000 rows.',
  'inventory',
  'WITH params AS (
  SELECT CAST(:college AS text) AS college_id,
         CAST(:library AS text) AS library_id,
         CAST(:statusGroup AS text) AS status_group,
         CAST(:statusDateFrom AS text) AS status_date_from,
         CAST(:statusDateTo AS text) AS status_date_to,
         CAST(:includeSuppressed AS text) AS include_suppressed
)
SELECT item.barcode AS "Barcode",
       instance.title AS "Title",
       item.effective_call_number_components__call_number AS "Call number",
       NULLIF(CONCAT_WS('' '', NULLIF(BTRIM(item.volume), ''''), NULLIF(BTRIM(item.enumeration), '''')), '''') AS "Volume/enumeration",
       COALESCE(library.name, ''(none)'') AS "Library",
       COALESCE(location.name, ''(none)'') AS "Location",
       item.status__name AS "Status",
       (item.status__date AT TIME ZONE ''America/New_York'')::date AS "Status date",
       COALESCE(material_type.name, ''(none)'') AS "Material type",
       item.hrid AS "Item HRID"
FROM inventory.item__t AS item
CROSS JOIN params AS p
LEFT JOIN inventory.location__t AS location ON location.id = item.effective_location_id
LEFT JOIN inventory.loclibrary__t AS library ON library.id = location.library_id
LEFT JOIN inventory.loccampus__t AS campus ON campus.id = location.campus_id
LEFT JOIN inventory.holdings_record__t AS holdings ON holdings.id = item.holdings_record_id
LEFT JOIN inventory.instance__t AS instance ON instance.id = holdings.instance_id
LEFT JOIN inventory.material_type__t AS material_type ON material_type.id = item.material_type_id
WHERE (p.college_id = ''__all__'' OR campus.id::text = p.college_id)
  AND (p.library_id = '''' OR library.id::text = p.library_id)
  AND (
    (p.status_group = ''all'' AND item.status__name IN (
      ''Missing'', ''Long missing'', ''Aged to lost'', ''Declared lost'', ''Lost and paid'', ''Claimed returned''
    ))
    OR (p.status_group = ''missing'' AND item.status__name IN (''Missing'', ''Long missing''))
    OR (p.status_group = ''lost'' AND item.status__name IN (''Aged to lost'', ''Declared lost'', ''Lost and paid''))
    OR (p.status_group = ''claimed'' AND item.status__name = ''Claimed returned'')
  )
  AND (NULLIF(p.status_date_from, '''') IS NULL OR item.status__date >= NULLIF(p.status_date_from, '''')::date::timestamp AT TIME ZONE ''America/New_York'')
  AND (NULLIF(p.status_date_to, '''') IS NULL OR item.status__date < (NULLIF(p.status_date_to, '''')::date + 1)::timestamp AT TIME ZONE ''America/New_York'')
  AND (p.include_suppressed = ''yes'' OR item.discovery_suppress IS NOT TRUE)
ORDER BY library.name NULLS LAST, location.name NULLS LAST,
         item.effective_shelving_order NULLS LAST, item.id
LIMIT 10000',
  '[{"name":"college","type":"select","label":"College","required":true,"description":"Choose one college or All colleges. A college must be selected before the report runs.","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT ''''::text AS value, ''Choose a college''::text AS label, 0 AS sort UNION ALL SELECT ''__all__'', ''All colleges'', 1 UNION ALL SELECT campus.id::text, campus.name, 2 FROM inventory.loccampus__t AS campus WHERE campus.id IS NOT NULL) AS choices ORDER BY sort, label, value"},{"name":"library","type":"select","label":"Library","required":false,"default":"","description":"Optional exact library filter.","placeholder":"All libraries","options_db":"folio","options_sql":"SELECT value, label FROM (SELECT library.id::text AS value, COALESCE(campus.code || '' · '', '''') || library.name AS label FROM inventory.loclibrary__t AS library LEFT JOIN inventory.loccampus__t AS campus ON campus.id = library.campus_id WHERE library.id IS NOT NULL) AS choices ORDER BY label, value"},{"name":"statusGroup","type":"select","label":"Status group","required":true,"default":"all","description":"Choose which missing, lost, and claimed returned statuses to include.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''missing'', ''Missing (Missing, Long missing)'', 0), (''lost'', ''Lost (Aged to lost, Declared lost, Lost and paid)'', 1), (''claimed'', ''Claimed returned'', 2), (''all'', ''All of these'', 3)) AS choices(value, label, sort) ORDER BY sort"},{"name":"statusDateFrom","type":"date","label":"Status date from","required":false,"default":"","description":"Optional inclusive start date in America/New_York."},{"name":"statusDateTo","type":"date","label":"Status date to","required":false,"default":"","description":"Optional inclusive end date in America/New_York."},{"name":"includeSuppressed","type":"select","label":"Include suppressed","required":true,"default":"no","description":"Suppression applies at the item level. Exclude keeps discovery_suppress false and NULL; include shows all items.","options_db":"folio","options_sql":"SELECT value, label FROM (VALUES (''no'', ''Exclude suppressed items'', 0), (''yes'', ''Include suppressed items'', 1)) AS choices(value, label, sort) ORDER BY sort"}]',
  'folio',
  10000,
  1,
  'manual'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `report_templates` WHERE `slug` = 'missing-and-lost-items');
