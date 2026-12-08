-- One row per paid AI call (Claude, OpenAI, Higgsfield), recorded on the server. Run once as MySQL root.
CREATE TABLE IF NOT EXISTS api_usage (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  provider VARCHAR(20) NOT NULL, model VARCHAR(80) NULL, source VARCHAR(80) NULL,
  input_tokens INT NOT NULL DEFAULT 0, output_tokens INT NOT NULL DEFAULT 0,
  cache_read_tokens INT NOT NULL DEFAULT 0, cache_write_tokens INT NOT NULL DEFAULT 0,
  web_searches INT NOT NULL DEFAULT 0, units DECIMAL(12,3) NOT NULL DEFAULT 0, unit_label VARCHAR(20) NULL,
  cost_usd DECIMAL(12,6) NOT NULL DEFAULT 0,
  KEY idx_usage_time (created_at), KEY idx_usage_provider (provider, created_at)
) ENGINE=InnoDB;
GRANT SELECT, INSERT ON api_usage TO 'socialflow_app'@'localhost';
