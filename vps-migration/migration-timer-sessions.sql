-- Every timer session (start → pause), recorded by the database itself, whoever moved the timer
-- (app, auto-timer cron, fix scripts). time_entries keeps only the day's total + the LAST start/pause,
-- so without this the individual sessions are lost.
CREATE TABLE IF NOT EXISTS timer_sessions (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  entry_id VARCHAR(64), post_id VARCHAR(64), post_title TEXT,
  user_email VARCHAR(255), user_name TEXT, entry_date VARCHAR(20),
  started_at VARCHAR(40), ended_at VARCHAR(40), seconds INT,
  recorded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ts_user (user_email), INDEX idx_ts_post (post_id), INDEX idx_ts_date (entry_date)
) ENGINE=InnoDB;

DROP TRIGGER IF EXISTS trg_timer_session;
CREATE TRIGGER trg_timer_session AFTER UPDATE ON time_entries FOR EACH ROW
  INSERT INTO timer_sessions (entry_id, post_id, post_title, user_email, user_name, entry_date, started_at, ended_at, seconds)
  SELECT NEW.id, NEW.post_id, NEW.post_title, NEW.user_email, NEW.user_name, NEW.date, OLD.started_at, NEW.paused_at,
         GREATEST(0, ROUND(COALESCE(NEW.total_seconds,0) - COALESCE(OLD.total_seconds,0)))
  FROM DUAL WHERE OLD.status = 'active' AND NEW.status <> 'active';
