-- When a client started and was archived (shown on archived clients), and a switch that stops the client's portal sign-in. Run once: sudo mysql socialflow < vps-migration/migration-client-dates.sql
ALTER TABLE clients ADD COLUMN started_on DATE NULL, ADD COLUMN archived_on DATE NULL, ADD COLUMN portal_off TINYINT(1) NOT NULL DEFAULT 0;
-- Started: the earliest sign of work we have (added to the system, first task, first subscription, first payment). It can be corrected in the app.
UPDATE clients c SET c.started_on = DATE(LEAST(
  c.created_at,
  COALESCE((SELECT MIN(p.created_at) FROM posts p WHERE BINARY p.client_id = BINARY c.id), c.created_at),
  COALESCE((SELECT MIN(CAST(LEFT(s.start_date,10) AS DATE)) FROM subscriptions s WHERE BINARY s.client_id = BINARY c.id AND LEFT(s.start_date,10) REGEXP '^20[0-9]{2}-[0-9]{2}-[0-9]{2}$'), c.created_at),
  COALESCE((SELECT MIN(CAST(LEFT(e.date,10) AS DATE)) FROM expenses e WHERE e.type = 'in' AND e.category = 'client_payment' AND LEFT(e.date,10) REGEXP '^20[0-9]{2}-[0-9]{2}-[0-9]{2}$'
    AND BINARY LOWER(TRIM(SUBSTRING_INDEX(e.description, '—', -1))) = BINARY LOWER(TRIM(c.name))), c.created_at)));
-- Archived: the last time the activity log says so.
UPDATE clients c SET c.archived_on = (SELECT DATE(MAX(a.performed_at)) FROM activity_logs a WHERE a.action = 'Client Hidden' AND BINARY TRIM(a.details) = BINARY TRIM(c.name)) WHERE c.status = 'hidden';
SELECT name AS archived_client, started_on, archived_on FROM clients WHERE status = 'hidden' ORDER BY archived_on DESC, name;
