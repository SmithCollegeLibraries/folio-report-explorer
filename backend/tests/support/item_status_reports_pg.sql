DROP SCHEMA IF EXISTS inventory CASCADE;
CREATE SCHEMA inventory;

CREATE TABLE inventory.loccampus__t (
  id uuid,
  code text,
  name text NOT NULL
);

CREATE TABLE inventory.loclibrary__t (
  id uuid,
  name text NOT NULL,
  campus_id uuid
);

CREATE TABLE inventory.location__t (
  id uuid PRIMARY KEY,
  name text NOT NULL,
  library_id uuid,
  campus_id uuid
);

CREATE TABLE inventory.material_type__t (
  id uuid,
  name text NOT NULL
);

CREATE TABLE inventory.instance__t (
  id uuid PRIMARY KEY,
  title text
);

CREATE TABLE inventory.holdings_record__t (
  id uuid PRIMARY KEY,
  instance_id uuid
);

CREATE TABLE inventory.item__t (
  id uuid PRIMARY KEY,
  barcode text,
  hrid text,
  holdings_record_id uuid,
  effective_location_id uuid,
  effective_call_number_components__call_number text,
  volume text,
  enumeration text,
  effective_shelving_order text,
  material_type_id uuid,
  status__name text,
  status__date timestamptz,
  discovery_suppress boolean
);

INSERT INTO inventory.loccampus__t (id, code, name) VALUES
  ('10000000-0000-4000-8000-000000000001', 'SC', 'Smith College'),
  ('10000000-0000-4000-8000-000000000002', 'FC', 'Five Colleges'),
  (NULL, 'IDLESS', 'Campus without id');

INSERT INTO inventory.loclibrary__t (id, name, campus_id) VALUES
  ('20000000-0000-4000-8000-000000000001', 'Neilson Library', '10000000-0000-4000-8000-000000000001'),
  ('20000000-0000-4000-8000-000000000002', 'Neilson Library', '10000000-0000-4000-8000-000000000002'),
  ('20000000-0000-4000-8000-000000000003', 'Neilson Library', '10000000-0000-4000-8000-000000000001'),
  (NULL, 'Library without id', '10000000-0000-4000-8000-000000000001');

INSERT INTO inventory.location__t (id, name, library_id, campus_id) VALUES
  ('30000000-0000-4000-8000-000000000001', 'Neilson Stacks', '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000002', 'No Library Location', NULL, '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000003', 'Dangling Library Location', '20000000-0000-4000-8000-000000000099', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000004', 'Dangling Campus Location', '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000099'),
  ('30000000-0000-4000-8000-000000000005', 'Five Colleges Stacks', '20000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000002'),
  ('30000000-0000-4000-8000-000000000006', 'Second Neilson Stacks', '20000000-0000-4000-8000-000000000003', '10000000-0000-4000-8000-000000000001');

INSERT INTO inventory.material_type__t (id, name) VALUES
  ('40000000-0000-4000-8000-000000000001', 'Book'),
  (NULL, 'Material type without id');

INSERT INTO inventory.instance__t (id, title)
SELECT ('60000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
       'Fixture title ' || item_number::text
FROM generate_series(1, 28) AS numbers(item_number);

INSERT INTO inventory.holdings_record__t (id, instance_id)
SELECT ('50000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
       ('60000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid
FROM generate_series(1, 28) AS numbers(item_number);

INSERT INTO inventory.item__t
  (id, barcode, hrid, holdings_record_id, effective_location_id,
   effective_call_number_components__call_number, volume, enumeration,
   effective_shelving_order, material_type_id, status__name, status__date,
   discovery_suppress)
SELECT
  ('70000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
  'BC-' || lpad(item_number::text, 3, '0'),
  'it' || lpad(item_number::text, 6, '0'),
  ('50000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
  ('30000000-0000-4000-8000-' || lpad(location_number::text, 12, '0'))::uuid,
  'QA ' || lpad(item_number::text, 3, '0'),
  volume,
  enumeration,
  lpad(item_number::text, 3, '0'),
  CASE WHEN material_type_number IS NULL THEN NULL
       ELSE ('40000000-0000-4000-8000-' || lpad(material_type_number::text, 12, '0'))::uuid
  END,
  status_name,
  status_date,
  suppressed
FROM (VALUES
  (1, 1, 1, 'Available', NULL::timestamptz, false, NULL::text, NULL::text),
  (2, 1, 1, 'Checked out', NULL::timestamptz, false, NULL::text, NULL::text),
  (3, 1, 1, 'Missing', '2026-01-14 04:59:59+00'::timestamptz, false, 'v. 1', 'no. 2'),
  (4, 1, NULL, 'Long missing', '2026-01-14 05:00:00+00'::timestamptz, false, 'v. 2', ''),
  (5, 1, 1, 'Aged to lost', '2026-07-14 03:59:59+00'::timestamptz, false, '', 'no. 4'),
  (6, 1, 1, 'Declared lost', '2026-07-14 04:00:00+00'::timestamptz, false, NULL::text, NULL::text),
  (7, 1, 1, 'Lost and paid', NULL::timestamptz, NULL::boolean, NULL::text, NULL::text),
  (8, 1, 1, 'Claimed returned', '2026-01-15 16:00:00+00'::timestamptz, false, NULL::text, NULL::text),
  (9, 1, 1, 'In process', NULL::timestamptz, false, NULL::text, NULL::text),
  (10, 1, 1, 'In process (non-requestable)', NULL::timestamptz, false, NULL::text, NULL::text),
  (11, 1, 1, 'In transit', NULL::timestamptz, false, NULL::text, NULL::text),
  (12, 1, 1, 'Awaiting pickup', NULL::timestamptz, false, NULL::text, NULL::text),
  (13, 1, 1, 'Awaiting delivery', NULL::timestamptz, false, NULL::text, NULL::text),
  (14, 1, 1, 'Paged', NULL::timestamptz, false, NULL::text, NULL::text),
  (15, 1, 1, 'On order', NULL::timestamptz, false, NULL::text, NULL::text),
  (16, 1, 1, 'Order closed', NULL::timestamptz, false, NULL::text, NULL::text),
  (17, 1, 1, 'Restricted', NULL::timestamptz, false, NULL::text, NULL::text),
  (18, 1, 1, 'Unavailable', NULL::timestamptz, false, NULL::text, NULL::text),
  (19, 1, 1, 'Unknown', NULL::timestamptz, false, NULL::text, NULL::text),
  (20, 1, 1, 'Withdrawn', NULL::timestamptz, false, NULL::text, NULL::text),
  (21, 1, 1, 'Intellectual item', NULL::timestamptz, false, NULL::text, NULL::text),
  (22, 2, NULL, NULL::text, NULL::timestamptz, NULL::boolean, NULL::text, NULL::text),
  (23, 2, NULL, 'Future status', NULL::timestamptz, false, NULL::text, NULL::text),
  (24, 1, 1, 'Missing', '2026-01-14 06:00:00+00'::timestamptz, true, NULL::text, NULL::text),
  (25, 3, 1, 'Lost and paid', '2026-01-15 16:00:00+00'::timestamptz, false, NULL::text, NULL::text),
  (26, 4, 1, 'Available', NULL::timestamptz, false, NULL::text, NULL::text),
  (27, 5, 2, 'Missing', '2026-02-01 16:00:00+00'::timestamptz, false, NULL::text, NULL::text),
  (28, 6, 1, 'Available', NULL::timestamptz, false, NULL::text, NULL::text)
) AS fixture_items(item_number, location_number, material_type_number, status_name, status_date, suppressed, volume, enumeration);
