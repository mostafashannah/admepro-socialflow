-- Attendance appeals (attendance-appeal.php). Run once as root:  sudo mysql socialflow < /var/www/socialflow/migration-attendance-appeals.sql
CREATE TABLE IF NOT EXISTS sf_attendance_appeals (
  id CHAR(36) NOT NULL PRIMARY KEY,
  record_id VARCHAR(64) NOT NULL,
  team_member_id VARCHAR(64) NOT NULL,
  member_name VARCHAR(190) NULL,
  work_date DATE NOT NULL,
  kind VARCHAR(20) NOT NULL,            -- time = wrong check in / out, deduction = the times are right, remove the deduction
  check_in VARCHAR(5) NULL,
  check_out VARCHAR(5) NULL,
  old_values TEXT NULL,
  reason TEXT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  decided_by VARCHAR(190) NULL,
  decision_note TEXT NULL,
  result TEXT NULL,
  decided_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  KEY member_day (team_member_id, work_date),
  KEY status_idx (status)
) DEFAULT CHARSET=utf8mb4;
