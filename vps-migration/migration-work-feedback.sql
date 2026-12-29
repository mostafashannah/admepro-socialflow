-- Why work was sent back (kind='back') and how good approved work was (kind='stars'). Written by work-feedback.php.
-- Only collected for now: no rating or commission reads this table.
CREATE TABLE IF NOT EXISTS work_feedback (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  kind VARCHAR(10) NOT NULL,
  post_id VARCHAR(64) NOT NULL, post_title TEXT, client_name TEXT,
  stage VARCHAR(30) NOT NULL,
  worker_email VARCHAR(190) NOT NULL DEFAULT '', am_email VARCHAR(190) NOT NULL DEFAULT '',
  by_email VARCHAR(190) NOT NULL, by_role VARCHAR(40) NOT NULL DEFAULT '',
  reason VARCHAR(10) NULL, stars TINYINT NULL,
  INDEX idx_wf_post (post_id), INDEX idx_wf_worker (worker_email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
