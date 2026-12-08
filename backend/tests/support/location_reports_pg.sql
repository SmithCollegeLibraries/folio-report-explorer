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
  id uuid,
  name text,
  code text,
  discovery_display_name text,
  is_active boolean,
  library_id uuid,
  campus_id uuid
);

CREATE TABLE inventory.material_type__t (
  id uuid,
  name text
);

CREATE TABLE inventory.instance__t (
  id uuid,
  title text
);

CREATE TABLE inventory.holdings_record__t (
  id uuid,
  instance_id uuid,
  permanent_location_id uuid,
  temporary_location_id uuid
);

CREATE TABLE inventory.item__t (
  id uuid,
  barcode text,
  hrid text,
  holdings_record_id uuid,
  effective_location_id uuid,
  permanent_location_id uuid,
  temporary_location_id uuid,
  effective_call_number_components__call_number text,
  volume text,
  enumeration text,
  copy_number text,
  effective_shelving_order text,
  material_type_id uuid,
  status__name text,
  discovery_suppress boolean,
  last_check_in__date_time timestamptz,
  metadata__updated_date timestamptz
);

INSERT INTO inventory.loccampus__t (id, code, name) VALUES
  ('10000000-0000-4000-8000-000000000001', 'SC', 'Smith College'),
  ('10000000-0000-4000-8000-000000000002', 'FC', 'Five Colleges'),
  (NULL, 'IDLESS', 'Campus without id');

INSERT INTO inventory.loclibrary__t (id, name, campus_id) VALUES
  ('20000000-0000-4000-8000-000000000001', 'Neilson Library', '10000000-0000-4000-8000-000000000001'),
  ('20000000-0000-4000-8000-000000000002', 'Neilson Library', '10000000-0000-4000-8000-000000000002'),
  (NULL, 'Library without id', '10000000-0000-4000-8000-000000000001');

INSERT INTO inventory.location__t (id, name, code, discovery_display_name, is_active, library_id, campus_id) VALUES
  ('30000000-0000-4000-8000-000000000001', 'Alpha Stacks', 'ALPHA-SC', 'SC Alpha', true, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000002', 'Beta Stacks', 'BETA', 'SC Beta', false, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000003', 'Alpha Stacks', 'ALPHA-FC', 'FC Alpha', NULL, '20000000-0000-4000-8000-000000000002', '10000000-0000-4000-8000-000000000002'),
  ('30000000-0000-4000-8000-000000000004', 'Empty Room', 'EMPTY', 'Empty Room', true, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000005', 'Suppressed Only', 'SUPP', 'Suppressed Only', false, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000006', 'Statuses', 'STATUSES', 'Statuses', true, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000007', 'Unknown State', 'UNKNOWN', 'Unknown State', NULL, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001'),
  ('30000000-0000-4000-8000-000000000008', 'Orphan Shelf', NULL, NULL, NULL, NULL, NULL),
  (NULL, 'Idless Shelf', 'IDLESS', 'Idless Shelf', true, '20000000-0000-4000-8000-000000000001', '10000000-0000-4000-8000-000000000001');

INSERT INTO inventory.material_type__t (id, name) VALUES
  ('40000000-0000-4000-8000-000000000001', 'Book');

INSERT INTO inventory.instance__t (id, title) VALUES
  ('90000000-0000-4000-8000-000000000001', 'Shelf fixture SL-B'),
  ('90000000-0000-4000-8000-000000000002', 'Shelf fixture SL-Z'),
  ('90000000-0000-4000-8000-000000000003', 'Shelf fixture SL-A1'),
  ('90000000-0000-4000-8000-000000000004', 'Shelf fixture SL-A2'),
  ('90000000-0000-4000-8000-000000000005', 'Shelf fixture SL-NULL'),
  ('90000000-0000-4000-8000-000000000006', 'Shelf fixture SL-SUP'),
  ('90000000-0000-4000-8000-000000000201', 'Temporary fixture TMP-001'),
  ('90000000-0000-4000-8000-000000000202', 'Temporary fixture TMP-002'),
  ('90000000-0000-4000-8000-000000000203', 'Temporary fixture TMP-003'),
  ('90000000-0000-4000-8000-000000000204', 'Holdings-only temporary item'),
  ('90000000-0000-4000-8000-000000000205', 'Temporary fixture TMP-005'),
  ('90000000-0000-4000-8000-000000000206', 'Temporary fixture TMP-006');

INSERT INTO inventory.holdings_record__t (id, instance_id, permanent_location_id, temporary_location_id)
SELECT ('80000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
       ('90000000-0000-4000-8000-' || lpad(item_number::text, 12, '0'))::uuid,
       '30000000-0000-4000-8000-000000000001', NULL
FROM generate_series(1, 6) AS numbers(item_number);

INSERT INTO inventory.holdings_record__t (id, instance_id, permanent_location_id, temporary_location_id) VALUES
  ('80000000-0000-4000-8000-000000000201', '90000000-0000-4000-8000-000000000201', NULL, NULL),
  ('80000000-0000-4000-8000-000000000202', '90000000-0000-4000-8000-000000000202', '30000000-0000-4000-8000-000000000001', NULL),
  ('80000000-0000-4000-8000-000000000203', '90000000-0000-4000-8000-000000000203', '30000000-0000-4000-8000-000000000001', NULL),
  ('80000000-0000-4000-8000-000000000204', '90000000-0000-4000-8000-000000000204', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000002'),
  ('80000000-0000-4000-8000-000000000205', '90000000-0000-4000-8000-000000000205', NULL, NULL),
  ('80000000-0000-4000-8000-000000000206', '90000000-0000-4000-8000-000000000206', NULL, NULL);

INSERT INTO inventory.item__t
  (id, barcode, hrid, holdings_record_id, effective_location_id, permanent_location_id, temporary_location_id,
   effective_call_number_components__call_number, volume, enumeration, copy_number, effective_shelving_order,
   material_type_id, status__name, discovery_suppress, last_check_in__date_time, metadata__updated_date)
VALUES
  ('70000000-0000-4000-8000-000000000001', 'SL-B', 'it-shelf-b', '80000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, 'A', NULL, NULL, 'C-1', 'B', '40000000-0000-4000-8000-000000000001', 'Available', false, '2026-02-01 12:00:00+00', '2026-02-02 12:00:00+00'),
  ('70000000-0000-4000-8000-000000000002', 'SL-Z', 'it-shelf-z', '80000000-0000-4000-8000-000000000002', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, 'Z', NULL, NULL, 'C-2', 'A', '40000000-0000-4000-8000-000000000001', 'Checked out', false, '2026-02-02 12:00:00+00', '2026-02-03 12:00:00+00'),
  ('70000000-0000-4000-8000-000000000004', 'SL-A2', 'it-shelf-a2', '80000000-0000-4000-8000-000000000004', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, 'A', NULL, NULL, 'C-4', 'A', '40000000-0000-4000-8000-000000000001', 'Available', false, NULL, '2026-01-04 12:00:00+00'),
  ('70000000-0000-4000-8000-000000000003', 'SL-A1', 'it-shelf-a1', '80000000-0000-4000-8000-000000000003', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, 'A', 'vol 3', 'no 3', 'C-3', 'A', '40000000-0000-4000-8000-000000000001', 'Missing', false, '2026-01-02 02:30:00+00', '2026-01-03 12:00:00+00'),
  ('70000000-0000-4000-8000-000000000005', 'SL-NULL', 'it-shelf-null', '80000000-0000-4000-8000-000000000005', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, '0', NULL, NULL, 'C-5', NULL, NULL, 'Missing', false, NULL, NULL),
  ('70000000-0000-4000-8000-000000000006', 'SL-SUP', 'it-shelf-sup', '80000000-0000-4000-8000-000000000006', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000001', NULL, 'A', NULL, NULL, 'C-6', 'C', '40000000-0000-4000-8000-000000000001', 'Available', true, NULL, NULL),
  ('70000000-0000-4000-8000-000000000007', NULL, 'it-suppressed-only', NULL, '30000000-0000-4000-8000-000000000005', '30000000-0000-4000-8000-000000000005', NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Available', true, NULL, NULL),
  ('70000000-0000-4000-8000-000000000008', NULL, 'it-unknown-active', NULL, '30000000-0000-4000-8000-000000000007', '30000000-0000-4000-8000-000000000007', NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Future', false, NULL, NULL);

INSERT INTO inventory.item__t (id, barcode, hrid, effective_location_id, effective_shelving_order, status__name, discovery_suppress)
SELECT ('70000000-0000-4000-8000-' || lpad((100 + status_number)::text, 12, '0'))::uuid,
       'STATUS-' || status_number::text,
       'it-status-' || status_number::text,
       '30000000-0000-4000-8000-000000000006',
       lpad(status_number::text, 3, '0'), status_name, false
FROM (VALUES
  (1, 'Available'), (2, 'Checked out'), (3, 'Missing'), (4, 'Long missing'),
  (5, 'Aged to lost'), (6, 'Declared lost'), (7, 'Lost and paid'), (8, 'Claimed returned'),
  (9, 'In process'), (10, 'In process (non-requestable)'), (11, 'In transit'), (12, 'Awaiting pickup'),
  (13, 'Awaiting delivery'), (14, 'Paged'), (15, 'On order'), (16, 'Order closed'),
  (17, 'Restricted'), (18, 'Unavailable'), (19, 'Unknown'), (20, 'Withdrawn'), (21, 'Intellectual item')
) AS statuses(status_number, status_name);

INSERT INTO inventory.item__t
  (id, barcode, hrid, holdings_record_id, effective_location_id, permanent_location_id, temporary_location_id,
   effective_call_number_components__call_number, copy_number, effective_shelving_order, material_type_id,
   status__name, discovery_suppress, last_check_in__date_time, metadata__updated_date)
VALUES
  ('70000000-0000-4000-8000-000000000201', 'TMP-001', 'it-tmp-001', '80000000-0000-4000-8000-000000000201', '30000000-0000-4000-8000-000000000003', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000003', 'T 1', '1', 'Z', '40000000-0000-4000-8000-000000000001', 'Checked out', false, NULL, '2026-01-02 02:30:00+00'),
  ('70000000-0000-4000-8000-000000000202', 'TMP-002', 'it-tmp-002', '80000000-0000-4000-8000-000000000202', '30000000-0000-4000-8000-000000000002', NULL, '30000000-0000-4000-8000-000000000002', 'T 2', '2', 'B', '40000000-0000-4000-8000-000000000001', 'Missing', false, NULL, NULL),
  ('70000000-0000-4000-8000-000000000203', 'TMP-003', 'it-tmp-003', '80000000-0000-4000-8000-000000000203', '30000000-0000-4000-8000-000000000003', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000003', 'T 3', '3', 'A', '40000000-0000-4000-8000-000000000001', 'Available', true, NULL, '2026-03-04 17:00:00+00'),
  ('70000000-0000-4000-8000-000000000204', 'TMP-004', 'it-tmp-004', '80000000-0000-4000-8000-000000000204', '30000000-0000-4000-8000-000000000002', '30000000-0000-4000-8000-000000000001', NULL, 'T 4', '4', 'D', '40000000-0000-4000-8000-000000000001', 'Available', false, NULL, NULL),
  ('70000000-0000-4000-8000-000000000205', 'TMP-005', 'it-tmp-005', '80000000-0000-4000-8000-000000000205', '30000000-0000-4000-8000-000000000001', '30000000-0000-4000-8000-000000000003', '30000000-0000-4000-8000-000000000001', 'T 5', '5', 'Y', '40000000-0000-4000-8000-000000000001', 'Available', false, NULL, '2026-03-04 17:00:00+00'),
  ('70000000-0000-4000-8000-000000000206', 'TMP-006', 'it-tmp-006', NULL, NULL, NULL, '30000000-0000-4000-8000-000000000099', 'T 6', '6', 'E', NULL, 'Missing', false, NULL, NULL);
