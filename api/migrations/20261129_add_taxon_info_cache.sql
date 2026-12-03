ALTER TABLE scans
  ADD COLUMN reference_photo_url VARCHAR(1024) NOT NULL DEFAULT '' AFTER taxon_url,
  ADD COLUMN wikipedia_url VARCHAR(512) NOT NULL DEFAULT '' AFTER reference_photo_url;

CREATE TABLE IF NOT EXISTS taxon_info_cache (
  cache_key VARCHAR(255) NOT NULL,
  payload_json LONGTEXT NOT NULL,
  cached_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (cache_key),
  KEY idx_taxon_info_cache_cached_at (cached_at)
) ENGINE=InnoDB;
