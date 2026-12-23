-- leave_credit_events only accepted 4 kinds of record. Salary charges and the yearly vacation renewal use two more, so they were not saved.
-- Run once: sudo mysql socialflow < /var/www/socialflow/migration-leave-record-types.sql   (safe to run again)
ALTER TABLE leave_credit_events MODIFY COLUMN credit_type VARCHAR(30) NOT NULL;
-- Salary charges made until now: add their missing record, so they show on the day and can be appealed.
INSERT INTO leave_credit_events (id, team_member_id, credit_type, amount, month_key, work_date, reason, created_at)
SELECT UUID(), d.team_member_id, 'salary_hours', d.hours, DATE_FORMAT(d.work_date, '%Y-%m'), d.work_date, d.reason, TIMESTAMP(d.work_date)
FROM sf_salary_deductions d
LEFT JOIN (SELECT team_member_id, work_date, reason FROM leave_credit_events WHERE credit_type = 'salary_hours') e
  ON CONVERT(e.team_member_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(d.team_member_id USING utf8mb4) COLLATE utf8mb4_unicode_ci
 AND e.work_date = d.work_date AND CONVERT(e.reason USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(d.reason USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE e.work_date IS NULL;
SELECT 'OK: the record types are ready' AS result, COUNT(*) AS salary_records FROM leave_credit_events WHERE credit_type = 'salary_hours';
