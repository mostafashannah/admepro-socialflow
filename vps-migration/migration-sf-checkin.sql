-- SocialFlow check-in (attendance from the app instead of the sheet). Run once as MySQL root.
CREATE TABLE IF NOT EXISTS sf_attendance_cfg (k VARCHAR(64) PRIMARY KEY, v TEXT) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS sf_office_ips (
  ip VARCHAR(64) PRIMARY KEY, source VARCHAR(20) NOT NULL,      -- 'fixed' (admin) or 'anchor' (office computer)
  first_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP, last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS sf_attendance_live (
  team_member_id VARCHAR(64), work_date DATE, last_seen DATETIME, last_ip VARCHAR(64), still_asked_at DATETIME NULL,
  PRIMARY KEY (team_member_id, work_date)
) ENGINE=InnoDB;
-- Test group: the people whose attendance comes from SocialFlow (everyone else stays on the sheet).
INSERT INTO sf_attendance_cfg (k, v)
  SELECT 'members', JSON_ARRAYAGG(LOWER(email)) FROM team_members WHERE status <> 'inactive' AND (name LIKE 'Monay%' OR name LIKE 'Eyad%')
  ON DUPLICATE KEY UPDATE v = VALUES(v);
INSERT IGNORE INTO sf_attendance_cfg (k, v) VALUES ('office', '{"lat":30.0638783,"lng":31.4733943,"radius":150}'), ('still_from', '18:00');
-- Office fixed IP (provider 1). Provider 2 is learned from the office iMac.
INSERT IGNORE INTO sf_office_ips (ip, source) VALUES ('196.221.69.122', 'fixed');
