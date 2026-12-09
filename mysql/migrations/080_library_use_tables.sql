CREATE TABLE IF NOT EXISTS library_use_places (
  source VARCHAR(32) NOT NULL,
  place_key VARCHAR(64) NOT NULL,
  name VARCHAR(255) NOT NULL,
  parent_key VARCHAR(64) NULL,
  capacity INT NULL,
  vendor_status VARCHAR(32) NULL,
  is_selected TINYINT(1) NOT NULL DEFAULT 0,
  is_aggregate_unstable TINYINT(1) NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (source, place_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS library_use_sync_settings (
  source VARCHAR(32) NOT NULL,
  backfill_from DATE NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS library_use_imports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  source VARCHAR(32) NOT NULL,
  place_key VARCHAR(64) NOT NULL,
  kind ENUM('sync','backfill','file') NOT NULL,
  range_start DATE NOT NULL,
  range_end DATE NOT NULL,
  status ENUM('running','ok','failed') NOT NULL DEFAULT 'running',
  rows_written INT NOT NULL DEFAULT 0,
  error_message VARCHAR(1000) NULL,
  started_by_user_id INT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_library_use_imports_progress (source, place_key, kind, status, range_start),
  CONSTRAINT fk_library_use_imports_user FOREIGN KEY (started_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS library_use_counts (
  source VARCHAR(32) NOT NULL,
  metric VARCHAR(48) NOT NULL,
  place_key VARCHAR(64) NOT NULL,
  grain ENUM('hour','day') NOT NULL,
  period_start DATETIME NOT NULL,
  value DECIMAL(14,4) NOT NULL,
  import_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (source, metric, place_key, grain, period_start),
  KEY idx_library_use_counts_place (source, place_key, grain, period_start),
  CONSTRAINT fk_library_use_counts_import FOREIGN KEY (import_id) REFERENCES library_use_imports (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
