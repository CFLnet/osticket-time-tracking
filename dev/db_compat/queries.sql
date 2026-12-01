-- The kinds of statements the plugin runs, written the way its PHP builds them.
-- Used by dev/db_compat/run.sh against older MySQL/MariaDB versions (Ubuntu 18.04 ships MySQL 5.7 / MariaDB 10.1).

-- Minimal stand-ins for the osTicket tables the reports join to.
CREATE TABLE ost_ticket (ticket_id int unsigned PRIMARY KEY, number varchar(20)) ENGINE=InnoDB;
CREATE TABLE ost_ticket__cdata (ticket_id int unsigned PRIMARY KEY, subject mediumtext) ENGINE=InnoDB;
CREATE TABLE ost_staff (staff_id int unsigned PRIMARY KEY, firstname varchar(32), lastname varchar(32), isactive tinyint(1)) ENGINE=InnoDB;
CREATE TABLE ost_organization (id int unsigned PRIMARY KEY, name varchar(128)) ENGINE=InnoDB;
INSERT INTO ost_ticket VALUES (1, '745542');
INSERT INTO ost_ticket__cdata VALUES (1, 'Front desk PC will not boot');
INSERT INTO ost_staff VALUES (1, 'Taylor', 'Tech', 1);
INSERT INTO ost_organization VALUES (1, 'Acme Dental');

-- Billing setup
INSERT INTO ost_time_rate SET name='Remote Support', rate_cents=10000, qb_item_name='Remote Support', active=1, updated=NOW(), created=NOW();
UPDATE ost_time_rate SET name='Remote Support', rate_cents=12500, qb_item_name='Remote Support', active=1, updated=NOW() WHERE id=1;
REPLACE INTO ost_time_org_setting SET org_id=1, default_rate_id=1, increment_minutes=15, minimum_minutes=NULL, qb_customer_name='Acme Dental, LLC', default_billable=0, updated=NOW();
INSERT INTO ost_time_prepaid_block SET org_id=1, minutes=600, purchased_date='2026-11-01', notes='', staff_id=1, created=NOW();

-- Time entries and audit
INSERT INTO ost_time_entry SET ticket_id=1, staff_id=1, org_id=1, thread_entry_id=NULL, work_date='2026-11-26', minutes=7, description='Checked cabling', billable=1, rate_id=1, rate_cents=12500, created=NOW(), updated=NOW();
UPDATE ost_time_entry SET updated=NOW(), work_date='2026-11-26', minutes=20, description='Checked cabling and switch', billable=0, rate_id=1, rate_cents=12500 WHERE id=1 AND batch_id IS NULL;
INSERT INTO ost_time_audit SET entry_id=1, staff_id=1, action='update', old_value='{"minutes":"7"}', new_value='{"minutes":"20","description":"Café ✓ ünïcode"}', created=NOW();

-- Timer (Unix seconds)
INSERT INTO ost_time_timer SET staff_id=1, ticket_id=1, started_at=UNIX_TIMESTAMP(), elapsed_seconds=0, updated=NOW();
UPDATE ost_time_timer SET elapsed_seconds=elapsed_seconds + GREATEST(0, CAST(UNIX_TIMESTAMP() + 5 AS SIGNED) - CAST(started_at AS SIGNED)), started_at=NULL, updated=NOW() WHERE staff_id=1 AND ticket_id=1;
UPDATE ost_time_timer SET started_at=UNIX_TIMESTAMP() + 100, updated=NOW() WHERE staff_id=1 AND ticket_id=1;
-- Clock stepped back: must not error.
UPDATE ost_time_timer SET elapsed_seconds=elapsed_seconds + GREATEST(0, CAST(UNIX_TIMESTAMP() AS SIGNED) - CAST(started_at AS SIGNED)), started_at=NULL, updated=NOW() WHERE staff_id=1 AND ticket_id=1;
DELETE FROM ost_time_timer WHERE staff_id=1 AND ticket_id=1;

-- Unbilled report query
SELECT e.*, t.number AS ticket_number, c.subject AS ticket_subject, s.firstname, s.lastname, o.name AS org_name, os.qb_customer_name
  FROM ost_time_entry e
  LEFT JOIN ost_ticket t ON t.ticket_id = e.ticket_id
  LEFT JOIN ost_ticket__cdata c ON c.ticket_id = e.ticket_id
  LEFT JOIN ost_staff s ON s.staff_id = e.staff_id
  LEFT JOIN ost_organization o ON o.id = e.org_id
  LEFT JOIN ost_time_org_setting os ON os.org_id = e.org_id
  WHERE e.batch_id IS NULL AND e.work_date >= '2026-11-01' AND e.work_date <= '2026-11-30' AND e.org_id = 1
  ORDER BY e.work_date, e.id;

-- Export marked as billed, then undo
START TRANSACTION;
INSERT INTO ost_time_billing_batch SET staff_id=1, format='qbo_invoice', date_from='2026-11-01', date_to=NULL, entry_count=1, filters='{"filters":{}}', minutes=20, amount_cents=6250, filename='qbo-invoices.csv', content='InvoiceNo,Customer\r\n9001,"Acme Dental, LLC"\r\n', created=NOW();
UPDATE ost_time_entry SET batch_id=1, updated=NOW() WHERE batch_id IS NULL AND id IN (1);
COMMIT;
START TRANSACTION;
SELECT id, undone FROM ost_time_billing_batch WHERE id=1 FOR UPDATE;
UPDATE ost_time_entry SET batch_id=NULL, updated=NOW() WHERE batch_id=1;
UPDATE ost_time_billing_batch SET undone=1, undone_by=1, undone_at=NOW() WHERE id=1;
COMMIT;
SELECT b.id, b.format, b.entry_count, b.amount_cents, b.undone, s.firstname FROM ost_time_billing_batch b LEFT JOIN ost_staff s ON s.staff_id=b.staff_id ORDER BY b.id DESC LIMIT 200;

-- Delete, as the Time tab does
DELETE FROM ost_time_entry WHERE id=1 AND batch_id IS NULL;
SELECT 'ALL STATEMENTS OK' AS result;
