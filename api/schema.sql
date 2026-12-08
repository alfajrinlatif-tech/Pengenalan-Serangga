CREATE DATABASE IF NOT EXISTS insectid
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE insectid;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(32) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_rate_limits (
  bucket_key CHAR(64) NOT NULL,
  window_started_at DATETIME NOT NULL,
  request_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key),
  KEY idx_api_rate_limits_window_started_at (window_started_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS scans (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NULL,
  common_name VARCHAR(255) NOT NULL,
  scientific_name VARCHAR(255) NOT NULL,
  description TEXT NOT NULL,
  food_info TEXT NULL,
  habitat TEXT NULL,
  physical_traits TEXT NULL,
  ecosystem_role TEXT NULL,
  confidence DECIMAL(6,5) NOT NULL DEFAULT 0,
  photo_path VARCHAR(512) NOT NULL,
  scanned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_scans_scanned_at (scanned_at),
  KEY idx_scans_scientific_name (scientific_name),
  KEY idx_scans_user_scanned_at (user_id, scanned_at),
  CONSTRAINT fk_scans_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;
