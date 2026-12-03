CREATE TABLE users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(32) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB;

ALTER TABLE scans
  ADD COLUMN user_id BIGINT UNSIGNED NULL AFTER id,
  ADD KEY idx_scans_user_scanned_at (user_id, scanned_at),
  ADD CONSTRAINT fk_scans_user
    FOREIGN KEY (user_id) REFERENCES users (id)
    ON DELETE SET NULL;
