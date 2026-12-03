CREATE TABLE api_rate_limits (
  bucket_key CHAR(64) NOT NULL,
  window_started_at DATETIME NOT NULL,
  request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key),
  KEY idx_api_rate_limits_window_started_at (window_started_at)
) ENGINE=InnoDB;
