-- Higgsfield jobs started from WhatsApp Pro (Yahia images, Ziad videos). Run once as MySQL root.
CREATE TABLE IF NOT EXISTS hf_jobs (
  id VARCHAR(36) PRIMARY KEY, phone VARCHAR(32), agent VARCHAR(16), kind VARCHAR(8), prompt TEXT,
  status_url VARCHAR(500), task_title VARCHAR(255), requested_by VARCHAR(120),
  status VARCHAR(20) NOT NULL DEFAULT 'pending', result_url TEXT NULL, error TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, finished_at DATETIME NULL, KEY idx_status (status)
) ENGINE=InnoDB;
GRANT SELECT, INSERT, UPDATE ON hf_jobs TO 'socialflow_app'@'localhost';
